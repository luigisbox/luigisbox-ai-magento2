<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\LinkedProductSelectBuilderInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

/**
 * The variants Magento's lowest-price provider prices configurable products by, chosen by its own
 * selects (stock, status and the session's customer group included) and loaded as it loads them.
 * The selects of many products run as one query.
 */
class ConfigurableVariants
{
    /** What Magento's lowest-price provider loads of a variant to price it. */
    private const ATTRIBUTES = [
        'price', 'special_price', 'special_from_date', 'special_to_date', 'tax_class_id',
    ];
    /** The column naming the configurable product a select row is for. */
    private const PARENT_COLUMN = 'luigisbox_ai_parent_id';
    /** Configurable products whose selects run in one query. */
    private const QUERY_PRODUCTS = 200;

    /**
     * @param LinkedProductSelectBuilderInterface $selectBuilder the configurable products' one,
     *     which selects the variants Magento prices a configurable product by
     */
    public function __construct(
        private readonly LinkedProductSelectBuilderInterface $selectBuilder,
        private readonly ResourceConnection $resource,
        private readonly ProductCollectionFactory $productCollectionFactory,
    ) {
    }

    /**
     * The variants Magento chooses from for each configurable product in the store view. When a
     * query of many products fails, each of its products is queried on its own, so only a product
     * whose selects fail fails; it is recorded in $errors and left out.
     *
     * @param int[] $productIds configurable products
     * @param array<int, \Throwable> $errors product ID => what its selects failed with
     * @return array<int, int[]> product ID => variant IDs
     */
    public function ids(int $storeId, array $productIds, array &$errors): array
    {
        $selects = [];
        foreach ($productIds as $productId) {
            try {
                $selects[$productId] = array_map(
                    fn (Select $select) => $select->columns([
                        self::PARENT_COLUMN => new \Zend_Db_Expr((string)$productId),
                    ]),
                    $this->selectBuilder->build($productId, $storeId)
                );
            } catch (\Throwable $e) {
                $errors[$productId] = $e;
            }
        }
        $variantIds = array_fill_keys(array_keys($selects), []);
        foreach (array_chunk($selects, self::QUERY_PRODUCTS, true) as $chunk) {
            try {
                $rows = $this->rows($chunk);
            } catch (\Throwable) {
                $rows = [];
                foreach ($chunk as $productId => $productSelects) {
                    try {
                        array_push($rows, ...$this->rows([$productSelects]));
                    } catch (\Throwable $e) {
                        $errors[$productId] = $e;
                        unset($variantIds[$productId]);
                    }
                }
            }
            foreach ($rows as $row) {
                // The variant's ID is the select's own first column, as Magento reads it; the
                // product's is the column added last.
                $variantIds[(int)end($row)][] = (int)$row[0];
            }
        }

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $variantIds);
    }

    /**
     * The variants with the given IDs, loaded as Magento's lowest-price provider loads them, with
     * their tier prices.
     *
     * @param int[] $ids
     * @return array<int, Product> variant ID => variant
     */
    public function load(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->productCollectionFactory->create()
            ->addAttributeToSelect(self::ATTRIBUTES)
            ->addIdFilter($ids)
            ->addTierPriceData()
            ->getItems();
    }

    /**
     * Rows of the selects by position: their columns may repeat a name (Magento\Weee adds the
     * columns of its tables, `entity_id` among them).
     *
     * @param Select[][] $selects each product's selects
     * @return array<int, array<int, string|null>> rows of the selects' own columns, then PARENT_COLUMN
     */
    private function rows(array $selects): array
    {
        $selects = array_merge([], ...array_values($selects));
        if ($selects === []) {
            return [];
        }

        return $this->resource->getConnection()->fetchAll(
            '(' . implode(') UNION ALL (', array_map(fn (Select $select) => (string)$select, $selects)) . ')',
            [],
            \Zend_Db::FETCH_NUM
        );
    }
}
