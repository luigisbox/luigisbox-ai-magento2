<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\GroupPrice;

use LuigisboxAi\Integration\Model\ProductParents;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type as ProductType;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Model\Group;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * MageDelight Price Per Customer's customer group prices (Magedelight_Customerprice 3.x): a group
 * gets `+`/`-` an amount or a percentage, kept in its own table. MageDelight applies it only to
 * logged-in customers, through the customer session, which a build does not have; this repeats
 * its calculation for a customer of the group without discounts of their own:
 *
 * - by default the group price is taken from the product's own `price` and is one of Magento's
 *   base prices (its `ppc_rule_price`), the lowest winning;
 * - with "Apply customer discount on final price" (`advanceprice`) it is taken from the final
 *   price as shown, tax included, and replaces it, so a `+` raises it.
 *
 * Products priced from others (dynamic bundles, configurable and grouped products) get it
 * through their parts, never from their own `price`.
 *
 * Prices of single customers, their discounts and their category discounts are not group prices
 * and are left out.
 */
class MageDelight
{
    private const MODULE = 'Magedelight_Customerprice';
    private const TABLE = 'md_customerprice_customergroupprice';
    private const ENABLED_PATH = 'customerprice/general/enable';
    private const GROUP_PRICES_PATH = 'customerprice/general/enable_customer_groupprice';
    private const ON_FINAL_PRICE_PATH = 'customerprice/general/advanceprice';

    /** @var array<int, array{value: string, percent: bool}>|null group ID => its rule */
    private ?array $rules = null;

    public function __construct(
        private readonly ModuleManager $moduleManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResourceConnection $resource,
    ) {
    }

    /**
     * A price MageDelight gives a customer of the group, without prices of their own, as one of
     * Magento's base prices (base currency, entered as the catalog's prices are), competing with
     * the special, tier and catalog rule prices; Magento computes the final price from it, tax
     * and currency included. Null when it gives none.
     */
    public function basePrice(StoreInterface $store, Product $product, int $groupId): ?float
    {
        $rule = $this->rule($store, $product, $groupId);
        if ($rule === null || $this->flag(self::ON_FINAL_PRICE_PATH, $store)) {
            return null;
        }
        $price = $this->apply($rule, (float)$product->getData('price'));

        return $price > 0 ? $price : null;
    }

    /**
     * What a customer of the group, without prices of their own, pays for the product in the
     * store view, given Magento's final price for the group as the catalog shows it (store view's
     * currency, tax included where the catalog shows it).
     */
    public function adjust(StoreInterface $store, Product $product, int $groupId, float $price): float
    {
        $rule = $this->rule($store, $product, $groupId);
        if ($rule === null || !$this->flag(self::ON_FINAL_PRICE_PATH, $store)) {
            return $price;
        }
        $adjusted = $this->apply($rule, $price);

        return $adjusted > 0 ? $adjusted : $price;
    }

    /** Forgets the rules read before, so a changed rule is seen at once. */
    public function reset(): void
    {
        $this->rules = null;
    }

    /**
     * The price with the group's rule applied as MageDelight does; 0 when the rule has no sign,
     * which MageDelight then ignores.
     *
     * @param array{value: string, percent: bool} $rule
     */
    private function apply(array $rule, float $price): float
    {
        $sign = substr($rule['value'], 0, 1);
        $amount = (float)substr($rule['value'], 1);
        $change = $rule['percent'] ? $price * $amount / 100 : $amount;

        return match ($sign) {
            '+' => $price + $change,
            '-' => $price - $change,
            default => 0.0,
        };
    }

    /**
     * The group's rule for the product; null for NOT LOGGED IN, as in MageDelight, and for a
     * product priced from others, which get the rule through them.
     *
     * @return array{value: string, percent: bool}|null
     */
    private function rule(StoreInterface $store, Product $product, int $groupId): ?array
    {
        if ($groupId === Group::NOT_LOGGED_IN_ID || !$this->hasOwnPrice($product) || !$this->appliesIn($store)) {
            return null;
        }

        return $this->rules()[$groupId] ?? null;
    }

    /** Whether the product's `price` is what it costs, rather than its price coming from others. */
    private function hasOwnPrice(Product $product): bool
    {
        return match ($product->getTypeId()) {
            Configurable::TYPE_CODE, ProductParents::GROUPED => false,
            ProductType::TYPE_BUNDLE => (int)$product->getData('price_type') !== ProductParents::BUNDLE_DYNAMIC_PRICE,
            default => true,
        };
    }

    private function appliesIn(StoreInterface $store): bool
    {
        return $this->moduleManager->isEnabled(self::MODULE)
            && $this->flag(self::ENABLED_PATH, $store)
            && $this->flag(self::GROUP_PRICES_PATH, $store);
    }

    private function flag(string $path, StoreInterface $store): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, (int)$store->getId());
    }

    /**
     * @return array<int, array{value: string, percent: bool}>
     */
    private function rules(): array
    {
        if ($this->rules === null) {
            $connection = $this->resource->getConnection();
            $this->rules = [];
            $rows = $connection->fetchAll(
                $connection->select()->from(
                    $this->resource->getTableName(self::TABLE),
                    ['group_id', 'value', 'price_type']
                )
            );
            foreach ($rows as $row) {
                $this->rules[(int)$row['group_id']] = [
                    'value' => trim((string)$row['value']),
                    'percent' => (bool)$row['price_type'],
                ];
            }
        }

        return $this->rules;
    }
}
