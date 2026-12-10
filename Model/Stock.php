<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockItemCriteriaInterfaceFactory;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A product's availability in a store view: MSI's salable stock of the store view's website
 * when MSI is on, the legacy stock otherwise. Never the legacy stock with MSI on: with several
 * warehouses it reports 0.
 *
 * MSI answers per SKU, querying its stock rows, reservations, source items, stock items and product
 * IDs for each one, and a configurable product's for its variants until one is salable; read()
 * reads those for many products and their variants at once (StockRows and MSI's own caches), and
 * MSI still queries any SKU not read. Without MSI, read() reads the products' legacy stock items at
 * once. MSI's caches and Magento's stock registry keep what they read for as long as the process
 * runs, so forget() empties them.
 */
class Stock
{
    private const BANDS = [[0, '0'], [5, '1-5'], [10, '5-10'], [100, '10-100']];
    private const TYPES_WITH_QUANTITY = ['simple', 'virtual', 'downloadable'];
    /** The modules whose per-SKU reads read() stands for: with any of them off, MSI reads differently. */
    private const READ_MODULES = [
        'Magento_Inventory', 'Magento_InventoryCatalog', 'Magento_InventoryConfiguration',
        'Magento_InventoryIndexer', 'Magento_InventoryReservations', 'Magento_InventorySales',
    ];
    /**
     * MSI's caches of what it read per SKU or product, and the property each keeps it in, emptied
     * by reflection where MSI cannot empty them itself (before 2.4.7). A class missing from the
     * installed MSI is skipped.
     */
    private const MSI_CACHES = [
        \Magento\InventoryCatalog\Model\Cache\ProductIdsBySkusStorage::class => 'storage',
        \Magento\InventoryCatalog\Model\Cache\ProductSkusByIdsStorage::class => 'storage',
        \Magento\InventoryCatalog\Model\Cache\ProductTypesBySkusStorage::class => 'storage',
        \Magento\InventoryCatalog\Model\Cache\LegacyStockStatusStorage::class => 'storage',
        \Magento\InventoryConfiguration\Model\LegacyStockItem\CacheStorage::class => 'cachedItems',
        \Magento\InventoryIndexer\Model\GetStockItemData\CacheStorage::class => 'cachedItemData',
    ];

    /**
     * Most SKUs MSI looks up at once: matching each SKU it finds to the SKUs asked takes time
     * growing with the square of their number.
     */
    private const SKU_LOOKUP_CHUNK = 500;

    /** @var array<int, int|null> website ID => MSI stock ID */
    private array $stockIds = [];

    /** @var array<string, StockItemInterface> SKU => its legacy stock item, read without MSI */
    private array $legacyStockItems = [];

    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly StockRegistryStorage $stockRegistryStorage,
        private readonly StockItemRepositoryInterface $stockItemRepository,
        private readonly StockItemCriteriaInterfaceFactory $stockItemCriteriaFactory,
        private readonly ModuleManager $moduleManager,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResourceConnection $resource,
        private readonly StockRows $stockRows,
        private readonly MetadataPool $metadataPool,
        // MSI is optional, so its services are fetched only when it is enabled.
        private readonly ObjectManagerInterface $objectManager,
    ) {
    }

    /**
     * Reads at once what MSI queries per SKU for the products' availability in the store view, the
     * configurable products' variants' included, or without MSI the products' legacy stock items,
     * and keeps it until forget(). Nothing is read where a module MSI's reads stand for is disabled.
     *
     * @param Product[] $products
     */
    public function read(StoreInterface $store, array $products): void
    {
        $this->forget();
        $stockId = $this->msiStockId($store);
        if ($stockId === null) {
            $this->readLegacyStockItems($products);

            return;
        }
        if ($products === [] || !$this->readsMsi()) {
            return;
        }
        $ownSkus = array_values(array_unique(
            array_map(fn (Product $product) => (string)$product->getSku(), $products)
        ));
        $variantSkus = $this->variantSkus($products);
        $skus = array_values(array_unique([...$ownSkus, ...array_values($variantSkus)]));
        if ($variantSkus !== []) {
            $this->lookUp(
                \Magento\InventoryCatalogApi\Model\GetSkusByProductIdsInterface::class,
                array_keys($variantSkus)
            );
        }
        foreach (array_chunk($skus, self::SKU_LOOKUP_CHUNK) as $chunk) {
            $this->lookUp(\Magento\InventoryCatalogApi\Model\GetProductTypesBySkusInterface::class, $chunk);
            $this->lookUp(\Magento\InventoryCatalogApi\Model\GetProductIdsBySkusInterface::class, $chunk);
        }
        // Read at once where MSI has the lookup (2.4.8); before, MSI reads them per SKU. Not the
        // variants': a stock item is a model, and MSI reads only as many variants' as it takes to
        // find a salable one.
        if (interface_exists(\Magento\InventoryConfiguration\Model\GetLegacyStockItemsInterface::class)) {
            $this->lookUp(\Magento\InventoryConfiguration\Model\GetLegacyStockItemsInterface::class, $ownSkus);
        }
        $defaultStockId = $this->objectManager
            ->get(\Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface::class)
            ->getId();
        $isDefault = $stockId === $defaultStockId;
        $this->stockRows->keep(
            $stockId,
            $skus,
            $isDefault ? $this->defaultStockRows($skus) : $this->stockIndexRows($stockId, $skus),
            // MSI looks up a product without a legacy stock status in its stock item.
            !$isDefault,
            $isDefault ? null : $this->assignedSkus($stockId, $skus),
            $this->reservations($stockId, $skus),
            $this->sourceQuantities($stockId, $skus)
        );
    }

    /**
     * Forgets what read() kept and what MSI's caches and Magento's stock registry keep of the SKUs
     * and products they were asked for, so that a long run does not keep every product it read.
     */
    public function forget(): void
    {
        $this->stockRows->forget();
        $this->legacyStockItems = [];
        $this->stockRegistryStorage->clean();
        foreach (self::MSI_CACHES as $class => $property) {
            if (!class_exists($class)) {
                continue;
            }
            $cache = $this->objectManager->get($class);
            if ($cache instanceof \Magento\Framework\ObjectManager\ResetAfterRequestInterface) {
                $cache->_resetState();
            } elseif (property_exists($cache, $property)) {
                (new \ReflectionProperty($class, $property))->setValue($cache, []);
            }
        }
    }

    /**
     * Reads the products' legacy stock items at once, as Magento's stock registry reads each: of a
     * product's items with an ID, the one of the lowest stock. A product without one is left to the
     * stock registry.
     *
     * @param Product[] $products
     */
    private function readLegacyStockItems(array $products): void
    {
        $skus = [];
        foreach ($products as $product) {
            $skus[(int)$product->getId()] = (string)$product->getSku();
        }
        if ($skus === []) {
            return;
        }
        $criteria = $this->stockItemCriteriaFactory->create();
        $criteria->setProductsFilter(array_keys($skus));
        foreach ($this->stockItemRepository->getList($criteria)->getItems() as $item) {
            $sku = $skus[(int)$item->getProductId()] ?? null;
            if ($sku === null || !$item->getItemId()) {
                continue;
            }
            $kept = $this->legacyStockItems[$sku] ?? null;
            if ($kept === null || (int)$item->getStockId() < (int)$kept->getStockId()) {
                $this->legacyStockItems[$sku] = $item;
            }
        }
    }

    /**
     * Has MSI look up the SKUs or product IDs at once, which it keeps in its cache. One it cannot
     * find is looked up, and reported, by MSI when it is asked for it.
     *
     * @param string[]|int[] $keys
     */
    private function lookUp(string $lookup, array $keys): void
    {
        try {
            $this->objectManager->get($lookup)->execute($keys);
        } catch (\Magento\Framework\Exception\NoSuchEntityException) {
            return;
        }
    }

    private function readsMsi(): bool
    {
        foreach (self::READ_MODULES as $module) {
            if (!$this->moduleManager->isEnabled($module)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The SKUs of the configurable products' variants, as MSI lists them to find a salable one.
     *
     * @param Product[] $products
     * @return array<int, string> variant ID => SKU
     */
    private function variantSkus(array $products): array
    {
        $configurableIds = [];
        foreach ($products as $product) {
            if ($product->getTypeId() === \Magento\ConfigurableProduct\Model\Product\Type\Configurable::TYPE_CODE) {
                $configurableIds[] = (int)$product->getId();
            }
        }
        if ($configurableIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $select = $connection->select()
            ->from(['link' => $this->resource->getTableName('catalog_product_super_link')], [])
            ->join(
                ['parent' => $this->resource->getTableName('catalog_product_entity')],
                "parent.$linkField = link.parent_id",
                []
            )
            ->join(
                ['variant' => $this->resource->getTableName('catalog_product_entity')],
                'variant.entity_id = link.product_id',
                ['entity_id', 'sku']
            )
            ->where('parent.entity_id IN (?)', $configurableIds, \Zend_Db::INT_TYPE);

        return array_map('strval', $connection->fetchPairs($select));
    }

    /**
     * The SKUs' rows of a stock's index, as MSI's GetStockItemData reads them.
     *
     * @param string[] $skus
     * @return array<string, array{quantity: string, is_salable: string}> SKU => row
     */
    private function stockIndexRows(int $stockId, array $skus): array
    {
        $stockIndex = $this->objectManager
            ->get(\Magento\InventoryIndexer\Model\StockIndexTableNameResolverInterface::class)
            ->execute($stockId);

        return $this->rowsBySku($this->productsBySku($skus)->join(
            ['stock' => $stockIndex],
            'stock.sku = product.sku',
            ['quantity', 'is_salable']
        ));
    }

    /**
     * The SKUs' legacy stock statuses, as MSI's GetStockItemData reads them for the default stock:
     * the product's first row.
     *
     * @param string[] $skus
     * @return array<string, array{quantity: string, is_salable: string}> SKU => row, of those with one
     */
    private function defaultStockRows(array $skus): array
    {
        return $this->rowsBySku($this->productsBySku($skus)
            ->join(
                ['status' => $this->resource->getTableName('cataloginventory_stock_status')],
                'status.product_id = product.entity_id',
                ['quantity' => 'qty', 'is_salable' => 'stock_status']
            )
            ->order(['status.website_id', 'status.stock_id']));
    }

    /**
     * @param string[] $skus
     * @return string[] the SKUs with a source in the stock
     */
    private function assignedSkus(int $stockId, array $skus): array
    {
        $connection = $this->resource->getConnection();
        $assigned = $this->productsBySku($skus)
            ->distinct()
            ->join(
                ['item' => $this->resource->getTableName('inventory_source_item')],
                'item.sku = product.sku',
                []
            )
            ->join(
                ['link' => $this->resource->getTableName('inventory_source_stock_link')],
                $connection->quoteInto('link.source_code = item.source_code AND link.stock_id = ?', $stockId),
                []
            );

        return array_map('strval', $connection->fetchCol($assigned));
    }

    /**
     * The sums of the SKUs' reservations in the stock, as MSI's GetReservationsQuantity sums them.
     *
     * @param string[] $skus
     * @return array<string, float> SKU => sum, of those with reservations
     */
    private function reservations(int $stockId, array $skus): array
    {
        $connection = $this->resource->getConnection();
        $select = $this->skusOnce($skus)
            ->join(
                ['reservation' => $this->resource->getTableName('inventory_reservation')],
                $connection->quoteInto('reservation.sku = product.sku AND reservation.stock_id = ?', $stockId),
                ['quantity' => new \Zend_Db_Expr('SUM(reservation.quantity)')]
            )
            ->group('product.sku');

        return array_map('floatval', $connection->fetchPairs($select));
    }

    /**
     * The quantities of the SKUs' in-stock items in the stock's enabled sources, as MSI's
     * GetProductAvailableQty sums them; a SKU listed has an item in stock, as MSI's
     * GetIsAnySourceItemInStock counts.
     *
     * @param string[] $skus
     * @return array<string, float> SKU => quantity, of those with an in-stock item
     */
    private function sourceQuantities(int $stockId, array $skus): array
    {
        $connection = $this->resource->getConnection();
        $select = $this->skusOnce($skus)
            ->join(
                ['item' => $this->resource->getTableName('inventory_source_item')],
                $connection->quoteInto('item.sku = product.sku AND item.status = ?', 1),
                ['quantity' => new \Zend_Db_Expr('SUM(item.quantity)')]
            )
            ->join(
                ['link' => $this->resource->getTableName('inventory_source_stock_link')],
                $connection->quoteInto('link.source_code = item.source_code AND link.stock_id = ?', $stockId),
                []
            )
            ->join(
                ['source' => $this->resource->getTableName('inventory_source')],
                $connection->quoteInto('source.source_code = link.source_code AND source.enabled = ?', 1),
                []
            )
            ->group('product.sku');

        return array_map('floatval', $connection->fetchPairs($select));
    }

    /**
     * The products with the SKUs, whose `sku` names each row by the SKU MSI is asked for: rows
     * joined by SKU match as MSI matches them.
     *
     * @param string[] $skus
     */
    private function productsBySku(array $skus): Select
    {
        return $this->resource->getConnection()->select()
            ->from(['product' => $this->resource->getTableName('catalog_product_entity')], ['sku'])
            ->where('product.sku IN (?)', $skus);
    }

    /**
     * The SKUs as productsBySku() names them, each in one row, for sums over the rows joined to
     * them: a SKU can have several product rows (Adobe Commerce keeps one per scheduled update).
     *
     * @param string[] $skus
     */
    private function skusOnce(array $skus): Select
    {
        return $this->resource->getConnection()->select()
            ->from(['product' => $this->productsBySku($skus)->distinct()], ['sku']);
    }

    /**
     * The first row of each SKU.
     *
     * @return array<string, array{quantity: string, is_salable: string}>
     */
    private function rowsBySku(Select $select): array
    {
        $rows = [];
        foreach ($this->resource->getConnection()->fetchAll($select) as $row) {
            $rows[(string)$row['sku']] ??= ['quantity' => $row['quantity'], 'is_salable' => $row['is_salable']];
        }

        return $rows;
    }

    /**
     * The product's availability, and the band of its quantity when that quantity tells how many
     * can be bought: never for a product whose stock is not managed, nor for an available one with
     * no quantity left (backorders).
     *
     * @return array{availability: int, stock_band?: string}
     */
    public function of(string $sku, string $typeId, StoreInterface $store): array
    {
        $hasQuantity = in_array($typeId, self::TYPES_WITH_QUANTITY, true);
        $stockId = $this->msiStockId($store);
        if ($stockId === null) {
            $item = $this->legacyStockItems[$sku]
                ?? $this->stockRegistry->getStockItemBySku($sku, (int)$store->getWebsiteId());
            $availability = $item->getIsInStock() ? 1 : 0;
            $quantity = null;
            if ($hasQuantity && $item->getManageStock()) {
                // None can be bought out of stock, whatever is left, as MSI's salable quantity tells.
                $quantity = $availability === 1 ? (float)$item->getQty() : 0.0;
            }

            return $this->withBand($availability, $quantity);
        }

        $availability = $this->objectManager->get(\Magento\InventorySalesApi\Api\IsProductSalableInterface::class)
            ->execute($sku, $stockId) ? 1 : 0;
        $quantity = null;
        // Configuration read of a salable product only: MSI reads none of a SKU not in the stock.
        if ($hasQuantity && ($availability === 0 || $this->objectManager
            ->get(\Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface::class)
            ->execute($sku, $stockId)
            ->isManageStock())
        ) {
            $quantity = (float)$this->objectManager
                ->get(\Magento\InventorySalesApi\Api\GetProductSalableQtyInterface::class)
                ->execute($sku, $stockId);
        }

        return $this->withBand($availability, $quantity);
    }

    /**
     * @param float|null $quantity null when it tells nothing
     * @return array{availability: int, stock_band?: string}
     */
    private function withBand(int $availability, ?float $quantity): array
    {
        $result = ['availability' => $availability];
        if ($quantity !== null && ($availability === 0 || $quantity > 0)) {
            $result['stock_band'] = $this->band($quantity);
        }

        return $result;
    }

    /** The MSI stock linked to the store view's website, or null when MSI is off. */
    private function msiStockId(StoreInterface $store): ?int
    {
        // Checked on every run: MSI can be switched off and on in a live shop.
        if (!$this->moduleManager->isEnabled('Magento_InventorySalesApi')) {
            return null;
        }
        $websiteId = (int)$store->getWebsiteId();
        if (!array_key_exists($websiteId, $this->stockIds)) {
            $websiteCode = $this->storeManager->getWebsite($websiteId)->getCode();
            $this->stockIds[$websiteId] = (int)$this->objectManager
                ->get(\Magento\InventorySalesApi\Api\StockResolverInterface::class)
                ->execute(\Magento\InventorySalesApi\Api\Data\SalesChannelInterface::TYPE_WEBSITE, $websiteCode)
                ->getStockId();
        }

        return $this->stockIds[$websiteId];
    }

    private function band(float $quantity): string
    {
        foreach (self::BANDS as [$upTo, $band]) {
            if ($quantity <= $upTo) {
                return $band;
            }
        }

        return '100+';
    }
}
