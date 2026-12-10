<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use LuigisboxAi\Integration\Model\GroupPrice\MageDelight;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type as ProductType;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Api\Data\StoreInterface;

/**
 * What a customer of each priced group pays for products in the store view being built, when
 * they have no prices of their own (`b2b:price_lists`): Magento's live price calculation run as
 * that group (tier prices, catalog price rules) per unit at the group's minimum sale quantity
 * (ProductPrice), changed by the supported pricing extension (MageDelight): its base prices
 * compete with the catalog rule price, and its changes apply to the final price.
 *
 * Magento's catalog tax reads the customer tax class from the session's group, so each group's
 * prices carry its own tax.
 *
 * Magento prices one customer group per request and keeps what it computed on the product and
 * in shared services. So each group is priced with the product's caches cleared, and a
 * configurable product's variants are chosen and priced here: Magento's lowest-price provider
 * would keep the variants it chose for the first group. They are chosen as it chooses them
 * (ConfigurableVariants), and the product costs the lowest of their prices.
 * The variants are loaded once, with their tier prices, and priced for each group on cleared
 * caches as the products are.
 *
 * A dynamic bundle is priced by Magento from its selections, which get the extension's base
 * prices as they are created (`prepareSelection`); the extension's changes to final prices do not
 * reach them. Magento keeps a bundle's amounts per bundle, option and selection in shared
 * services, never per group, so they are emptied before each group.
 *
 * What is the same for every group is read once per page: a grouped product's parts and a dynamic
 * bundle's selections, product by product, and the variants as said. Magento's variant select
 * depends on the group, so for each group the selects of all the page's configurable products
 * run as one query.
 */
class GroupPrices
{
    private const CACHE_PREFIX = '_cache_instance_';
    /** Set on a dynamic bundle while its selections are priced for a group here. */
    public const PRICING_SELECTIONS = 'luigisbox_ai_pricing_selections';
    /**
     * Magento\Bundle's shared services keeping a bundle's amounts, and the property they keep them
     * in, emptied by reflection where Magento cannot empty them itself (before 2.4.7).
     *
     * Neither class is @api and both properties are private, checked the same in 2.4.4 to 2.4.8.
     * From 2.4.7 both services implement ResetAfterRequestInterface and are emptied through it, so
     * the reflection runs on 2.4.4 to 2.4.6 only.
     * Were a property renamed there, the reflection would throw and every product of a page
     * holding a bundle would fail to build, never be sent with another group's prices.
     */
    private const BUNDLE_AMOUNT_CACHES = [
        \Magento\Bundle\Pricing\Price\BundleOptions::class => 'optionSelectionAmountCache',
        \Magento\Bundle\Pricing\Adjustment\Calculator::class => 'optionAmount',
    ];

    /** @var array{id: int, store: StoreInterface, group: int, rule_prices: array<int, float>}|null */
    private ?array $bundle = null;

    /** @var array<int, Product> variant ID => the variant, loaded once for all groups */
    private array $variants = [];

    public function __construct(
        private readonly PriceGroups $priceGroups,
        private readonly ProductPrice $productPrice,
        private readonly CustomerSession $customerSession,
        private readonly ConfigurableVariants $configurableVariants,
        private readonly MageDelight $mageDelight,
        // Magento\Bundle is optional, so its services are fetched only when a bundle is priced.
        private readonly ObjectManagerInterface $objectManager,
    ) {
    }

    /**
     * The price of each product for each group, in the order of the groups, or the error it failed
     * with. Runs in the store view's emulated storefront, as the documents are built.
     *
     * @param Product[] $products
     * @return array<int, array<int, float>|\Throwable> product ID => group ID => price, or error
     */
    public function prices(StoreInterface $store, array $products): array
    {
        $this->priceGroups->reset();
        $this->priceGroups->logLeftOut();
        $this->mageDelight->reset();
        $byId = [];
        foreach ($products as $product) {
            $byId[(int)$product->getId()] = $product;
        }
        $products = $byId;
        $prices = [];
        $errors = [];
        $configurables = array_filter($products, fn (Product $p) => $p->getTypeId() === Configurable::TYPE_CODE);
        $hasBundles = array_filter($products, fn (Product $p) => $p->getTypeId() === ProductType::TYPE_BUNDLE) !== [];
        $previousGroup = $this->customerSession->getData('customer_group_id');
        $this->variants = [];
        $parts = $this->groupedParts($products, $errors);
        $selectionIds = $this->bundleSelectionIds($products, $errors);
        // Every product whose catalog rule price is read for a group, but the variants.
        $ruled = array_values(array_unique(array_merge(
            array_keys($products),
            array_map(fn (Product $part) => (int)$part->getId(), array_merge([], ...array_values($parts))),
            ...array_values($selectionIds)
        )));
        try {
            foreach ($this->priceGroups->ids() as $groupId) {
                $this->customerSession->setCustomerGroupId($groupId);
                if ($hasBundles) {
                    $this->clearBundleAmounts();
                }
                $variantPrices = $this->variantPrices(
                    $store,
                    $groupId,
                    array_diff_key($configurables, $errors),
                    $errors
                );
                $rulePrices = $this->productPrice->rulePrices($store, $ruled);
                foreach ($products as $product) {
                    $productId = (int)$product->getId();
                    if (isset($errors[$productId])) {
                        continue;
                    }
                    try {
                        // A configurable product none of whose variants Magento would sell to the
                        // group costs what Magento says.
                        $price = $variantPrices[$productId] ?? $this->ownPrice(
                            $store,
                            $product,
                            $groupId,
                            $rulePrices,
                            $parts[$productId] ?? [],
                            $selectionIds[$productId] ?? []
                        );
                        $prices[$productId][$groupId] = round($price, 2);
                    } catch (\Throwable $e) {
                        $errors[$productId] = $e;
                    }
                }
            }
        } finally {
            $this->customerSession->setCustomerGroupId($previousGroup);
            foreach ($products as $product) {
                $this->clearCaches($product);
            }
            foreach (array_merge([], ...array_values($parts)) as $part) {
                $this->clearCaches($part);
            }
            if ($hasBundles) {
                $this->clearBundleAmounts();
            }
            $this->variants = [];
        }

        return $errors + $prices;
    }

    /**
     * Gives a selection of the dynamic bundle being priced here the lowest of its catalog rule
     * price and the pricing extension's base price for the group, as the storefront gives them to
     * a customer of the group, since Magento sums the bundle from its selections. Other bundles'
     * selections are left alone.
     */
    public function prepareSelection(Product $bundle, Product $selection): void
    {
        if ($this->bundle === null || $this->bundle['id'] !== (int)$bundle->getId()) {
            return;
        }
        $rulePrice = $this->bundle['rule_prices'][(int)$selection->getId()] ?? null;
        $lowest = $this->lowestBasePrice($this->bundle['store'], $selection, $this->bundle['group'], $rulePrice);
        // Without an extension's lower price, Magento reads the rule price itself.
        if ($lowest !== $rulePrice) {
            $selection->setData(ProductPrice::RULE_PRICE, $this->productPrice->rulePriceData($lowest));
            $selection->reloadPriceInfo();
        }
    }

    /**
     * The parts of each grouped product, as Magento lists them, loaded once for all groups with
     * their minimum sale quantities. A product whose parts fail to load is recorded in $errors.
     *
     * @param array<int, Product> $products product ID => product
     * @param array<int, \Throwable> $errors
     * @return array<int, Product[]> product ID => its parts
     */
    private function groupedParts(array $products, array &$errors): array
    {
        $parts = [];
        foreach ($products as $productId => $product) {
            if ($product->getTypeId() !== ProductParents::GROUPED) {
                continue;
            }
            try {
                $parts[$productId] = array_values($product->getTypeInstance()->getAssociatedProducts($product));
            } catch (\Throwable $e) {
                $errors[$productId] = $e;
            }
        }
        $all = array_merge([], ...array_values($parts));
        if ($all !== []) {
            $this->productPrice->readMinSaleQuantities($all);
        }

        return $parts;
    }

    /**
     * The selections of each dynamic bundle, read once for all groups. A product whose selections
     * fail to read is recorded in $errors.
     *
     * @param array<int, Product> $products product ID => product
     * @param array<int, \Throwable> $errors
     * @return array<int, int[]> product ID => its selections' product IDs
     */
    private function bundleSelectionIds(array $products, array &$errors): array
    {
        $selectionIds = [];
        foreach ($products as $productId => $product) {
            if (!$this->isDynamicBundle($product)) {
                continue;
            }
            try {
                $selectionIds[$productId] = [];
                foreach ($product->getTypeInstance()->getChildrenIds($productId, false) as $optionSelectionIds) {
                    foreach ($optionSelectionIds as $selectionId) {
                        $selectionIds[$productId][] = (int)$selectionId;
                    }
                }
            } catch (\Throwable $e) {
                unset($selectionIds[$productId]);
                $errors[$productId] = $e;
            }
        }

        return $selectionIds;
    }

    private function isDynamicBundle(Product $product): bool
    {
        return $product->getTypeId() === ProductType::TYPE_BUNDLE
            && (int)$product->getData('price_type') === ProductParents::BUNDLE_DYNAMIC_PRICE;
    }

    /**
     * The product's own price for the group, from Magento's calculation on cleared caches. A
     * grouped product costs, as in Magento, the lowest price of its parts, each changed by the
     * pricing extension as the part itself is.
     *
     * @param array<int, float> $rulePrices product ID => catalog rule price for the group, of the
     *     product, its parts and its selections
     * @param Product[] $parts a grouped product's parts (groupedParts())
     * @param int[] $selectionIds a dynamic bundle's selections (bundleSelectionIds())
     */
    private function ownPrice(
        StoreInterface $store,
        Product $product,
        int $groupId,
        array $rulePrices,
        array $parts,
        array $selectionIds
    ): float {
        $this->clearCaches($product);
        $rulePrice = $rulePrices[(int)$product->getId()] ?? null;
        if ($product->getTypeId() === ProductParents::GROUPED && $parts !== []) {
            $prices = [];
            foreach ($parts as $part) {
                // Nothing Magento computed for another group is reused.
                $this->clearCaches($part);
                $prices[] = $this->priced($store, $part, $groupId, $rulePrices[(int)$part->getId()] ?? null);
            }

            return min($prices);
        }

        if (!$this->isDynamicBundle($product)) {
            return $this->priced($store, $product, $groupId, $rulePrice);
        }
        $this->bundle = [
            'id' => (int)$product->getId(),
            'store' => $store,
            'group' => $groupId,
            'rule_prices' => array_intersect_key($rulePrices, array_flip($selectionIds)),
        ];
        $product->setData(self::PRICING_SELECTIONS, true);
        try {
            return $this->priced($store, $product, $groupId, $rulePrice);
        } finally {
            $product->unsetData(self::PRICING_SELECTIONS);
            $this->bundle = null;
        }
    }

    /**
     * What the group pays for the product: Magento's final price with the catalog rule price and
     * the pricing extension's base price among its base prices, as the catalog shows it, changed
     * by the extension.
     */
    private function priced(StoreInterface $store, Product $product, int $groupId, ?float $rulePrice): float
    {
        $product->setData(
            ProductPrice::RULE_PRICE,
            $this->productPrice->rulePriceData($this->lowestBasePrice($store, $product, $groupId, $rulePrice))
        );
        $product->reloadPriceInfo();

        return $this->mageDelight->adjust($store, $product, $groupId, $this->productPrice->finalPrice($product));
    }

    /**
     * The lowest of the catalog rule price and the pricing extension's base price of the product
     * for the group; null when there is none.
     */
    private function lowestBasePrice(StoreInterface $store, Product $product, int $groupId, ?float $rulePrice): ?float
    {
        $basePrice = $this->mageDelight->basePrice($store, $product, $groupId);

        return $basePrice !== null && ($rulePrice === null || $basePrice < $rulePrice) ? $basePrice : $rulePrice;
    }

    /**
     * The price of each configurable product for the group: the lowest price of the variants
     * Magento chooses from for it. A product whose variants fail to load is recorded in $errors.
     *
     * @param Product[] $configurables
     * @param array<int, \Throwable> $errors
     * @return array<int, float> product ID => price
     */
    private function variantPrices(StoreInterface $store, int $groupId, array $configurables, array &$errors): array
    {
        $variantIds = $this->configurableVariants->ids((int)$store->getId(), array_keys($configurables), $errors);
        $allIds = array_values(array_unique(array_merge([], ...array_values($variantIds))));
        if ($allIds === []) {
            return [];
        }
        $variants = $this->variants($allIds);
        $rulePrices = $this->productPrice->rulePrices($store, array_keys($variants));
        $prices = [];
        foreach ($variantIds as $productId => $ids) {
            try {
                foreach ($ids as $variantId) {
                    if (isset($variants[$variantId])) {
                        $variant = $variants[$variantId];
                        // Nothing Magento computed for another group is reused.
                        $this->clearCaches($variant);
                        $price = $this->priced($store, $variant, $groupId, $rulePrices[$variantId] ?? null);
                        $prices[$productId] = min($price, $prices[$productId] ?? $price);
                    }
                }
            } catch (\Throwable $e) {
                $errors[$productId] = $e;
            }
        }

        return $prices;
    }

    /**
     * The variants with the given IDs, loaded with their tier prices and minimum sale quantities
     * for the first group that needs them and kept for the others.
     *
     * @param int[] $ids
     * @return array<int, Product> variant ID => variant
     */
    private function variants(array $ids): array
    {
        $missing = array_values(array_diff($ids, array_keys($this->variants)));
        if ($missing !== []) {
            $loaded = $this->configurableVariants->load($missing);
            $this->productPrice->readMinSaleQuantities($loaded);
            $this->variants += $loaded;
        }

        return array_intersect_key($this->variants, array_flip($ids));
    }

    /**
     * Empties the bundle amounts Magento keeps per bundle, option and selection, so the next group
     * is not given the amounts of the previous one.
     */
    private function clearBundleAmounts(): void
    {
        foreach (self::BUNDLE_AMOUNT_CACHES as $class => $property) {
            $service = $this->objectManager->get($class);
            if ($service instanceof ResetAfterRequestInterface) {
                $service->_resetState();
            } else {
                (new \ReflectionProperty($class, $property))->setValue($service, []);
            }
        }
    }

    /**
     * Drops what Magento computed for the product and what was set on it for a group: its
     * prices, its rule price, and the children (bundle selections, grouped products) its type
     * keeps with prices of their own.
     */
    private function clearCaches(Product $product): void
    {
        foreach (array_keys($product->getData()) as $key) {
            if (str_starts_with((string)$key, self::CACHE_PREFIX)) {
                $product->unsetData($key);
            }
        }
        $product->unsetData(ProductPrice::RULE_PRICE);
        $product->reloadPriceInfo();
    }
}
