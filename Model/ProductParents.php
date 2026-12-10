<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type as ProductType;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Api\Data\StoreInterface;

/**
 * The parent whose variant group a product joins: a configurable product it is a variant of, a
 * grouped product it is a part of, or a bundle it is a part of when it is not visible in search
 * itself (one that is stays a product of its own). Only a parent shown in search is joined.
 */
class ProductParents
{
    /** Magento\GroupedProduct's type, named so the module does not depend on it. */
    public const GROUPED = 'grouped';
    /** Magento\Bundle's dynamic price type (`price_type`): priced from its selections. */
    public const BUNDLE_DYNAMIC_PRICE = 0;
    /** Types of the products that are the primary of a variant group, in the order a part joins them. */
    public const TYPES = [Configurable::TYPE_CODE, self::GROUPED, ProductType::TYPE_BUNDLE];
    /** The visibilities of a product shown in search. */
    public const SEARCHABLE_VISIBILITY = [Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool,
        private readonly ProductCollectionFactory $productCollectionFactory,
    ) {
    }

    /**
     * The parent each of the products joins in the store view: the first of its candidates() shown
     * in search there, as chosen() picks it. The candidates are loaded in the store view with the
     * attributes, and with their URLs when asked; one outside the store view's website is never
     * joined.
     *
     * @param Product[] $products loaded with their visibility
     * @param string[] $attributes what to load of the parents, beside their status and visibility
     * @return array<int, Product> child ID => parent
     */
    public function joined(StoreInterface $store, array $products, array $attributes, bool $withUrls = false): array
    {
        $candidates = $this->candidates($products);
        if ($candidates === []) {
            return [];
        }
        $collection = $this->productCollectionFactory->create()
            ->setStoreId((int)$store->getId())
            ->addStoreFilter($store)
            ->addAttributeToSelect([...$attributes, 'status', 'visibility'])
            ->addIdFilter(array_values(array_unique(array_merge(...$candidates))));
        if ($withUrls) {
            $collection->addUrlRewrite();
        }

        return $this->chosen($candidates, $collection->getItems());
    }

    /**
     * The parents each of the products could join, read at once, in the order it joins them: by
     * type (TYPES), then by the lowest link ID, as Magento's own `getParentIdsByChild()` lists them.
     *
     * @param Product[] $products
     * @return array<int, int[]> child ID => parent IDs
     */
    public function candidates(array $products): array
    {
        $byId = [];
        foreach ($products as $product) {
            $byId[(int)$product->getId()] = $product;
        }
        if ($byId === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $select = $connection->select()
            ->from(['relation' => $this->resource->getTableName('catalog_product_relation')], ['child_id'])
            ->join(
                ['parent' => $this->resource->getTableName('catalog_product_entity')],
                "parent.$linkField = relation.parent_id",
                ['entity_id', 'type_id']
            )
            ->where('relation.child_id IN (?)', array_keys($byId), \Zend_Db::INT_TYPE)
            ->where('parent.type_id IN (?)', self::TYPES)
            ->order(['relation.child_id', 'relation.parent_id']);
        $byType = array_fill_keys(self::TYPES, []);
        foreach ($connection->fetchAll($select) as $row) {
            $childId = (int)$row['child_id'];
            if ($row['type_id'] !== ProductType::TYPE_BUNDLE || !$this->isSearchable($byId[$childId])) {
                $byType[$row['type_id']][$childId][] = (int)$row['entity_id'];
            }
        }
        $candidates = [];
        foreach ($byType as $parentIdsByChild) {
            foreach ($parentIdsByChild as $childId => $parentIds) {
                $candidates[$childId] = [...($candidates[$childId] ?? []), ...$parentIds];
            }
        }

        return $candidates;
    }

    /**
     * The parent each product joins: the first of its candidates shown in search (enabled and
     * visible in search) among the given parents.
     *
     * @param array<int, int[]> $candidates child ID => parent IDs
     * @param array<int, Product> $parents parent ID => parent, as loaded in the store view
     * @return array<int, Product> child ID => parent
     */
    public function chosen(array $candidates, array $parents): array
    {
        $chosen = [];
        foreach ($candidates as $childId => $parentIds) {
            foreach ($parentIds as $parentId) {
                $parent = $parents[$parentId] ?? null;
                if ($parent !== null
                    && (int)$parent->getStatus() === Status::STATUS_ENABLED
                    && $this->isSearchable($parent)
                ) {
                    $chosen[$childId] = $parent;
                    break;
                }
            }
        }

        return $chosen;
    }

    /** Whether the product is shown in search on its own, by its visibility. */
    public function isSearchable(Product $product): bool
    {
        return in_array((int)$product->getVisibility(), self::SEARCHABLE_VISIBILITY, true);
    }
}
