<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Pricing\Price\FinalPrice;
use Magento\Catalog\Pricing\Price\RegularPrice;
use Magento\Catalog\Pricing\Price\TierPrice;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogRule\Model\ResourceModel\Rule as RuleResource;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Pricing\Amount\AmountInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Tax\Helper\Data as TaxHelper;
use Magento\Tax\Model\Calculation as TaxCalculation;

/**
 * A product's price as the storefront shows it now, to the store view, customer group and
 * customer it runs as, per unit at the product's minimum sale quantity. Live price calculation,
 * never the price index: with several warehouses the index holds 0 for bundles, and it misses
 * price changes made by extensions. Catalog price rules come from Magento's catalog rule index, as
 * on the storefront.
 *
 * A configurable product costs what the cheapest of the variants Magento prices it by costs, and a
 * grouped product what its cheapest part costs, each at its own minimum sale quantity. The variants
 * are chosen as Magento's lowest-price provider chooses them (by its own select, stock and status
 * included) and loaded as it loads them, for many products at once by readVariants() and kept until
 * the next read or forget(); a product not read has its own read. Magento's provider would keep
 * every product's variants for as long as the process runs.
 *
 * Each price is sent as the storefront displays it (with tax when it displays prices including tax
 * or both), and also without and with tax: Magento's amounts carry the tax when the catalog's
 * prices include it or the storefront displays it, and otherwise the tax of the store view's
 * default tax destination is added here, as Magento would add it.
 */
class ProductPrice
{
    /** Set on a product, Magento's catalog rule price reads it instead of querying the rule index. */
    public const RULE_PRICE = 'catalog_rule_price';
    /** Set on a product, Magento prices it at this quantity. */
    private const QUANTITY = 'qty';
    /** Set on a product: its stock item's own minimum sale quantity, false when it uses the setting's. */
    private const MIN_SALE_QTY = 'luigisbox_ai_min_sale_qty';
    /** Magento's tax adjustment of a price amount. */
    private const TAX = 'tax';
    /** Suffixes of a price's fields: as displayed, without tax, with tax. */
    private const TAX_SUFFIXES = ['', '_excl_tax', '_incl_tax'];

    /** @var array<string, Product[]> store ID/customer group/product ID => its variants, from readVariants() */
    private array $variants = [];

    public function __construct(
        private readonly RuleResource $ruleResource,
        private readonly TimezoneInterface $timezone,
        private readonly CustomerSession $customerSession,
        private readonly ResourceConnection $resource,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly ConfigurableVariants $configurableVariants,
        private readonly TaxHelper $taxHelper,
        private readonly TaxCalculation $taxCalculation,
    ) {
    }

    /**
     * `price`, the unit price at the minimum sale quantity; `price_old` when that is discounted (a
     * special price or a catalog price rule), the undiscounted price at that quantity; `price_from`
     * when a larger quantity costs less per unit (tier prices). Each as displayed, and suffixed
     * `_excl_tax` and `_incl_tax`.
     *
     * @return array<string, float>
     */
    public function fields(Product $product): array
    {
        $parts = $this->parts($product);
        $this->readMinSaleQuantities($parts);
        $offers = array_map(fn (Product $part) => $this->offer($part), $parts);
        if ($offers === []) {
            $offers = [$this->offer($product)];
        }
        $price = $this->lowest(array_column($offers, 'price'));
        $fields = $this->named('price', $price);
        $undiscounted = $this->lowest(array_column($offers, 'undiscounted'));
        if ($undiscounted[0] > $price[0]) {
            $fields += $this->named('price_old', $undiscounted);
        }
        $lowest = $this->lowest(array_column($offers, 'from'));
        if ($lowest[0] < $price[0]) {
            $fields += $this->named('price_from', $lowest);
        }

        return $fields;
    }

    /** Magento's final price per unit at the product's minimum sale quantity, as displayed. */
    public function finalPrice(Product $product): float
    {
        return $this->atQuantity(
            $product,
            $this->minSaleQty($product),
            fn () => $this->displayed($this->finalAmount($product))
        );
    }

    /**
     * Reads at once what pricing the collection's products needs: their tier prices, catalog rule
     * prices (readRulePrices()), minimum sale quantities (readMinSaleQuantities()) and the variants
     * of the configurable ones (readVariants()).
     */
    public function read(StoreInterface $store, ProductCollection $collection): void
    {
        $products = $collection->getItems();
        if ($products === []) {
            return;
        }
        $collection->addTierPriceData();
        $this->readRulePrices($store, $products);
        $this->readMinSaleQuantities($products);
        $this->readVariants($store, $products);
    }

    /**
     * The catalog price rules' prices of the products in the store view today, for the session's
     * customer group, read at once.
     *
     * @param int[] $productIds
     * @return array<int, float> product ID => rule price, for those a rule applies to
     */
    public function rulePrices(StoreInterface $store, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return array_map('floatval', $this->ruleResource->getRulePrices(
            $this->timezone->scopeDate((int)$store->getId()),
            (int)$store->getWebsiteId(),
            (int)$this->customerSession->getCustomerGroupId(),
            $productIds
        ));
    }

    /**
     * Sets on the products the catalog price rules' prices that Magento's catalog rule price would
     * read for each of them in the store view now (rulePrices(); false for a product no rule
     * applies to, which Magento reads as none).
     *
     * @param Product[] $products
     */
    private function readRulePrices(StoreInterface $store, array $products): void
    {
        $rulePrices = $this->rulePrices(
            $store,
            array_values(array_map(fn (Product $product) => (int)$product->getId(), $products))
        );
        foreach ($products as $product) {
            $product->setData(self::RULE_PRICE, $this->rulePriceData($rulePrices[(int)$product->getId()] ?? null));
        }
    }

    /**
     * A catalog rule price as Magento's catalog rule price reads it from the product: false for
     * none, a numeric string otherwise, so a rule price of 0 (a full discount) still counts.
     */
    public function rulePriceData(?float $rulePrice): string|false
    {
        return $rulePrice === null ? false : sprintf('%.6F', $rulePrice);
    }

    /**
     * Reads at once the variants each configurable product among the products is priced by in the
     * store view, for the session's customer group (ConfigurableVariants), with their catalog rule
     * prices, tier prices and minimum sale quantities, and keeps them until the next read or
     * forget(). A product whose variants fail to read here has its own read when priced.
     *
     * @param Product[] $products
     */
    private function readVariants(StoreInterface $store, array $products): void
    {
        $this->forget();
        $productIds = [];
        foreach ($products as $product) {
            if ($product->getTypeId() === Configurable::TYPE_CODE) {
                $productIds[] = (int)$product->getId();
            }
        }
        if ($productIds === []) {
            return;
        }
        $storeId = (int)$store->getId();
        $errors = [];
        $variantIds = $this->configurableVariants->ids($storeId, $productIds, $errors);
        try {
            $loaded = $this->configurableVariants->load(
                array_values(array_unique(array_merge([], ...array_values($variantIds))))
            );
            $this->readRulePrices($store, $loaded);
            $this->readMinSaleQuantities(array_values($loaded));
        } catch (\Throwable) {
            return;
        }
        foreach ($variantIds as $productId => $ids) {
            $this->variants[$this->variantKey($storeId, $productId)] = array_values(
                array_intersect_key($loaded, array_flip($ids))
            );
        }
    }

    public function forget(): void
    {
        $this->variants = [];
    }

    /**
     * Sets on the products their stock items' own minimum sale quantities, read at once; products
     * already read are skipped.
     *
     * @param Product[] $products
     */
    public function readMinSaleQuantities(array $products): void
    {
        $unread = array_filter($products, fn (Product $product) => !$product->hasData(self::MIN_SALE_QTY));
        if ($unread === []) {
            return;
        }
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAssoc(
            $connection->select()
                ->from(
                    $this->resource->getTableName('cataloginventory_stock_item'),
                    ['product_id', 'use_config_min_sale_qty', 'min_sale_qty']
                )
                ->where('product_id IN (?)', array_map(fn (Product $product) => (int)$product->getId(), $unread))
                ->where('website_id = ?', (int)$this->stockConfiguration->getDefaultScopeId())
        );
        foreach ($unread as $product) {
            $row = $rows[(int)$product->getId()] ?? null;
            $product->setData(
                self::MIN_SALE_QTY,
                $row === null || (int)$row['use_config_min_sale_qty'] ? false : (float)$row['min_sale_qty']
            );
        }
    }

    /**
     * The unit price of a product sold on its own at its minimum sale quantity, that price without
     * its discounts (undiscounted()), and the lowest unit price at any quantity it may be bought in,
     * each as prices().
     *
     * @return array{price: float[], undiscounted: float[], from: float[]}
     */
    private function offer(Product $product): array
    {
        $minimum = $this->minSaleQty($product);
        [$price, $undiscounted, $quantities] = $this->atQuantity($product, $minimum, fn () => [
            $this->prices($product, $this->finalAmount($product)),
            $this->undiscounted($product),
            $this->tierQuantities($product, $minimum),
        ]);
        $atQuantities = [$price];
        foreach ($quantities as $quantity) {
            $atQuantities[] = $this->atQuantity(
                $product,
                $quantity,
                fn () => $this->prices($product, $this->finalAmount($product))
            );
        }

        return ['price' => $price, 'undiscounted' => $undiscounted, 'from' => $this->lowest($atQuantities)];
    }

    /**
     * The unit price at the quantity the product is priced at without special prices and catalog
     * price rules, as prices(): the regular price, or the tier price applying at that quantity when
     * lower. A tier price is the price of the quantity, not a discount. A bundle's tier price is a
     * percentage of its regular price.
     *
     * @return float[]
     */
    private function undiscounted(Product $product): array
    {
        $priceInfo = $product->getPriceInfo();
        $regularAmount = $priceInfo->getPrice(RegularPrice::PRICE_CODE)->getAmount();
        $regular = $this->prices($product, $regularAmount);
        $tierPrice = $priceInfo->getPrice(TierPrice::PRICE_CODE);
        // Magento\Bundle is optional: instanceof a class that is not there is false.
        if ($tierPrice instanceof \Magento\Bundle\Pricing\Price\DiscountProviderInterface) {
            $percent = $tierPrice->getDiscountPercent();

            return $percent
                ? $this->lowest([$regular, $this->prices($product, $regularAmount, $percent / 100)])
                : $regular;
        }
        if ($tierPrice->getValue() === false) {
            return $regular;
        }

        return $this->lowest([$regular, $this->prices($product, $tierPrice->getAmount())]);
    }

    /**
     * The amount, or the share of it, as the storefront displays it, without tax and with tax.
     *
     * @return float[]
     */
    private function prices(Product $product, AmountInterface $amount, float $share = 1.0): array
    {
        $exclTax = (float)$amount->getValue(self::TAX) * $share;
        $inclTax = $amount->hasAdjustment(self::TAX)
            ? (float)$amount->getValue() * $share
            : $exclTax + $this->tax($product, $exclTax);

        return [$this->displayed($amount, $share), round($exclTax, 2), round($inclTax, 2)];
    }

    /**
     * The amount, or the share of it, as the storefront displays it: without tax where it displays
     * prices excluding tax, otherwise with the tax the amount carries.
     */
    private function displayed(AmountInterface $amount, float $share = 1.0): float
    {
        return round((float)($this->taxHelper->displayPriceExcludingTax()
            ? $amount->getValue(self::TAX)
            : $amount->getValue()) * $share, 2);
    }

    /**
     * The tax on a price without tax, for the store view's default tax destination (or the
     * customer's address) and the customer's tax class.
     */
    private function tax(Product $product, float $price): float
    {
        $customerId = $this->customerSession->getCustomerId();
        $request = $this->taxCalculation->getRateRequest(null, null, null, null, $customerId)
            ->setProductClassId($product->getTaxClassId());
        $rate = (float)$this->taxCalculation->getRate($request);

        return (float)$this->taxCalculation->calcTaxAmount($price, $rate, false, true);
    }

    /**
     * Of several prices(), the one displayed lowest.
     *
     * @param float[][] $prices
     * @return float[]
     */
    private function lowest(array $prices): array
    {
        usort($prices, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $prices[0];
    }

    /**
     * A price's fields: as displayed, without tax, with tax.
     *
     * @param float[] $prices prices()
     * @return array<string, float>
     */
    private function named(string $field, array $prices): array
    {
        $fields = [];
        foreach (self::TAX_SUFFIXES as $index => $suffix) {
            $fields[$field . $suffix] = $prices[$index];
        }

        return $fields;
    }

    /**
     * The products Magento prices a configurable product (the variants it chooses from) or a grouped
     * product (its parts) by; none for other products.
     *
     * @return Product[]
     */
    private function parts(Product $product): array
    {
        $productId = (int)$product->getId();
        $storeId = (int)$product->getStoreId();

        return match ($product->getTypeId()) {
            Configurable::TYPE_CODE => $this->variants[$this->variantKey($storeId, $productId)]
                ?? $this->variantsOf($storeId, $productId),
            ProductParents::GROUPED => array_values($product->getTypeInstance()->getAssociatedProducts($product)),
            default => [],
        };
    }

    private function variantKey(int $storeId, int $productId): string
    {
        return $storeId . '/' . (int)$this->customerSession->getCustomerGroupId() . '/' . $productId;
    }

    /**
     * The variants Magento's lowest-price provider prices the configurable product by in the store
     * view, for the session's customer group (ConfigurableVariants).
     *
     * @return Product[]
     */
    private function variantsOf(int $storeId, int $productId): array
    {
        $errors = [];
        $ids = $this->configurableVariants->ids($storeId, [$productId], $errors);
        if (isset($errors[$productId])) {
            throw $errors[$productId];
        }

        return array_values($this->configurableVariants->load($ids[$productId]));
    }

    /**
     * The quantities above the minimum from which a tier price applies to the customer group, of
     * those Magento lists: cheaper than the price at the quantity the product is priced at.
     *
     * @return float[]
     */
    private function tierQuantities(Product $product, float $minimum): array
    {
        $quantities = [];
        foreach ($product->getPriceInfo()->getPrice(TierPrice::PRICE_CODE)->getTierPriceList() as $tier) {
            if ((float)$tier['price_qty'] > $minimum) {
                $quantities[] = (float)$tier['price_qty'];
            }
        }

        return $quantities;
    }

    /**
     * The least a customer of the session's group may buy of the product: its stock item's own
     * minimum sale quantity, or the setting's for the group.
     */
    private function minSaleQty(Product $product): float
    {
        $this->readMinSaleQuantities([$product]);
        $own = $product->getData(self::MIN_SALE_QTY);

        return $own !== false ? (float)$own : (float)$this->stockConfiguration->getMinSaleQty(
            null,
            (int)$this->customerSession->getCustomerGroupId()
        );
    }

    /**
     * What the callback computes from the product's prices at the quantity: Magento prices a
     * product at the quantity set on it, and at 1 without one.
     */
    private function atQuantity(Product $product, float $quantity, callable $compute): mixed
    {
        if ($quantity <= 1) {
            return $compute();
        }
        $previous = $product->getData(self::QUANTITY);
        $product->setData(self::QUANTITY, $quantity);
        $product->reloadPriceInfo();
        try {
            return $compute();
        } finally {
            if ($previous === null) {
                $product->unsetData(self::QUANTITY);
            } else {
                $product->setData(self::QUANTITY, $previous);
            }
            $product->reloadPriceInfo();
        }
    }

    private function finalAmount(Product $product): AmountInterface
    {
        return $product->getPriceInfo()->getPrice(FinalPrice::PRICE_CODE)->getAmount();
    }
}
