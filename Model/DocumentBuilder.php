<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\Source\Table as OptionTable;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Laminas\Uri\Uri as LaminasUri;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Finished documents for a catalog, built in each of its store views from what Magento's own
 * storefront computes there (final prices, URLs, stock, translations) and merged (CatalogDocument).
 */
class DocumentBuilder
{
    /** Attributes that become their own fields, or carry nothing useful for search. */
    private const SKIPPED_ATTRIBUTES = [
        'name', 'sku', 'price', 'special_price', 'special_from_date', 'special_to_date', 'cost', 'status',
        'visibility', 'url_key', 'url_path', 'image', 'small_image', 'thumbnail', 'swatch_image',
        'media_gallery', 'gallery', 'tier_price', 'quantity_and_stock_status', 'category_ids',
        'options_container', 'page_layout', 'custom_layout', 'custom_layout_update', 'custom_layout_update_file',
        'custom_design', 'custom_design_from', 'custom_design_to', 'msrp_display_actual_price_type',
        'gift_message_available', 'tax_class_id', 'has_options', 'required_options', 'links_purchased_separately',
        'links_title', 'samples_title', 'links_exist', 'shipment_type', 'price_type', 'sku_type', 'weight_type',
        'price_view', 'meta_title', 'meta_keyword', 'meta_description', 'country_of_manufacture',
        'entity_id', 'attribute_set_id', 'type_id', 'created_at', 'updated_at', 'minimal_price',
        'news_from_date', 'news_to_date', 'image_label', 'small_image_label', 'thumbnail_label',
    ];
    private const BRAND_ATTRIBUTES = ['brand', 'manufacturer'];
    /** Inputs whose value is HTML, sent as plain text. */
    private const HTML_INPUTS = ['textarea', 'texteditor', 'pagebuilder'];
    /** Prefix of a field the catalog keeps from browsers. */
    private const PRIVATE_PREFIX = 'private:';

    /** @var array<string, string> category ID => path, per root */
    private array $categoryPaths = [];

    /** @var array<int, array<string, string>> store ID => category ID => storefront URL */
    private array $categoryUrls = [];

    /** @var array<int, array<string, string>> store ID => brand option ID => label */
    private array $brandLabels = [];

    /** @var array<int, array<string, true>> store ID => IDs of categories whose whole branch is active */
    private array $sentCategoryIds = [];

    /**
     * @var array<string, array<int, array{value: mixed, label: mixed}>> attribute code => the options
     *     the page's products have, as Magento's option table source lists them
     */
    private array $pageOptions = [];

    public function __construct(
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly Configurable $configurable,
        private readonly StoreManagerInterface $storeManager,
        private readonly Emulation $emulation,
        private readonly Stock $stock,
        private readonly EavConfig $eavConfig,
        private readonly Config $config,
        private readonly Labels $labels,
        private readonly Articles $articles,
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool,
        private readonly ProductPrice $productPrice,
        private readonly GroupPrices $groupPrices,
        private readonly ProductParents $productParents,
        private readonly CatalogDocument $catalogDocument,
        private readonly PlainText $plainText,
    ) {
    }

    /**
     * Documents for the given objects in the catalog of the given store views (primary first), keyed
     * by `@id` (`product/123`). An object that belongs in none of them maps to null (delete); one
     * that failed to build maps to ['error' => message] and must not be treated as deleted.
     *
     * @param int[] $storeIds
     * @param int[] $ids
     * @return array<string, array{document: array, fingerprint: string}|array{error: string}|null>
     */
    public function build(array $storeIds, string $objectType, array $ids): array
    {
        $this->resetCaches();

        return $this->merged(
            $storeIds,
            $objectType,
            fn (StoreInterface $store) => $this->entries($store, $objectType, $ids)
        );
    }

    /**
     * @param int[] $ids
     * @return array<string, array{document: array}|array{error: string}|null>
     */
    private function entries(StoreInterface $store, string $objectType, array $ids): array
    {
        return match ($objectType) {
            Queue::TYPE_CATEGORY => $this->categories($store, $ids),
            Queue::TYPE_BRAND => $this->brands($store, $ids),
            Queue::TYPE_ARTICLE => $this->articles($store, $ids),
            default => $this->products($store, $ids),
        };
    }

    /**
     * One product as the catalog of the given store views would get it now: its document and
     * fingerprint, or why it is left out, or the error it failed to build with; and for each of
     * the store views, by code, its document there, or why it is left out, or its error.
     *
     * @param int[] $storeIds
     * @return array{document: ?array, fingerprint: ?string, reason: ?string, error: ?string,
     *     store_views: array<string, array{document: ?array, reason: ?string, error: ?string}>}
     */
    public function inspect(array $storeIds, int $productId): array
    {
        $this->resetCaches();

        $results = [];
        $entries = [];
        foreach ($storeIds as $storeId) {
            $result = ['document' => null, 'reason' => null, 'error' => null];
            try {
                $result = $this->inStore(
                    $storeId,
                    fn (StoreInterface $store) => $this->inspectIn($store, $productId, $result)
                );
            } catch (\Throwable $e) {
                $result = $this->errorEntry($e) + $result;
            }
            $results[$this->storeCode($storeId)] = $result;
            $entries[$this->config->marketKey($storeId)] = match (true) {
                $result['error'] !== null => ['error' => $result['error']],
                $result['document'] !== null => ['document' => $result['document']],
                default => null,
            };
        }
        $merged = $this->catalogDocument->merge(Queue::TYPE_PRODUCT, $entries);
        $reason = null;
        if ($merged === null) {
            $reasons = array_map(fn (array $result) => (string)$result['reason'], $results);
            $reason = count($reasons) === 1 ? reset($reasons) : implode('; ', array_map(
                fn (string $code, string $storeReason) => $code . ': ' . $storeReason,
                array_keys($reasons),
                $reasons
            ));
        }

        return [
            'document' => $merged['document'] ?? null,
            'fingerprint' => $merged['fingerprint'] ?? null,
            'reason' => $reason,
            'error' => $merged['error'] ?? null,
            'store_views' => $results,
        ];
    }

    /**
     * @param array{document: ?array, reason: ?string, error: ?string} $result
     * @return array{document: ?array, reason: ?string, error: ?string}
     */
    private function inspectIn(StoreInterface $store, int $productId, array $result): array
    {
        $collection = $this->productCollection($store)->addAttributeToFilter('entity_id', $productId);
        $products = $collection->getItems();
        $product = reset($products);
        if (!$product) {
            $exists = $this->productCollectionFactory->create()->addIdFilter([$productId])->getSize() > 0;
            $result['reason'] = $exists ? "Not in this store view's website" : 'No such product';

            return $result;
        }
        $parent = $this->productParents->joined($store, [$product], ['*'], true)[$productId] ?? null;
        $result['reason'] = $this->exclusionReason($product, $parent);
        if ($result['reason'] !== null) {
            return $result;
        }
        // Built the way a page of products is built for sending, so the check shows what is sent.
        $entry = $this->renderProducts(
            $store,
            $collection,
            [$productId => $product],
            $parent === null ? [] : [$productId => $parent]
        )['product/' . $productId] ?? null;

        return array_merge($result, $entry ?? []);
    }

    /**
     * Every object of a type that belongs in the catalog of the given store views, with its `@id`
     * there and its fingerprint, one page at a time. Objects that failed to build are included with
     * a null fingerprint and `@id`, never left out.
     *
     * Objects are built page by page, products by ascending ID among those in the store views'
     * websites, so a product deleted meanwhile shifts nothing and no live product is skipped. Each
     * page is yielded as soon as it is built, with
     * only the IDs and fingerprints of its objects, and nothing of it is kept once the next page is
     * asked for. An object is in one page only, but objects in different pages can share an `@id`.
     *
     * $beforePage is called with the IDs about to be built together, before they are. Objects in $skip
     * are not built and are included as failed; those in $oneAtATime are each built alone.
     *
     * @param int[] $storeIds
     * @param ?callable(int[]): void $beforePage
     * @param int[] $skip
     * @param int[] $oneAtATime
     * @return iterable<int, array<string, array{id: ?string, fingerprint: ?string}>> pages of object key
     *     (`product/123`) => entry
     */
    public function fingerprints(
        array $storeIds,
        string $objectType,
        int $pageSize = 500,
        ?callable $beforePage = null,
        array $skip = [],
        array $oneAtATime = [],
    ): iterable {
        $this->resetCaches();

        if ($objectType === Queue::TYPE_PRODUCT) {
            $lastId = 0;
            do {
                $ids = $this->productIdsAfter($storeIds, $lastId, $pageSize);
                if ($ids !== []) {
                    yield $this->fingerprintPage($storeIds, $objectType, $ids, $beforePage, $skip, $oneAtATime);
                    $lastId = max($ids);
                }
            } while (count($ids) === $pageSize);

            return;
        }
        $ids = [];
        foreach ($storeIds as $storeId) {
            $ids = [...$ids, ...$this->inStore($storeId, fn (StoreInterface $store) => match ($objectType) {
                Queue::TYPE_CATEGORY => array_map('intval', array_keys($this->categoryPathsUnder($store))),
                Queue::TYPE_BRAND => array_map('intval', array_intersect(
                    $this->usedBrandIds($store, $pageSize),
                    array_map('strval', array_keys($this->brandLabels($store)))
                )),
                default => $this->articles->publishedIds($store),
            })];
        }
        // In pages, as products: a post carries its whole text.
        foreach (array_chunk(array_values(array_unique($ids)), $pageSize) as $page) {
            yield $this->fingerprintPage($storeIds, $objectType, $page, $beforePage, $skip, $oneAtATime);
        }
    }

    /**
     * The fingerprints of a page of objects, as fingerprints() yields it.
     *
     * @param int[] $storeIds
     * @param int[] $ids
     * @param int[] $skip
     * @param int[] $oneAtATime
     * @return array<string, array{id: ?string, fingerprint: ?string}>
     */
    private function fingerprintPage(
        array $storeIds,
        string $objectType,
        array $ids,
        ?callable $beforePage,
        array $skip,
        array $oneAtATime,
    ): array {
        $page = [];
        $toBuild = array_values(array_diff($ids, $skip));
        foreach (array_intersect($ids, $skip) as $id) {
            $page[$objectType . '/' . $id] = ['id' => null, 'fingerprint' => null];
        }
        $alone = array_values(array_intersect($toBuild, $oneAtATime));
        $together = array_values(array_diff($toBuild, $oneAtATime));
        $parts = array_map(fn (int $id) => [$id], $alone);
        if ($together !== []) {
            $parts[] = $together;
        }
        foreach ($parts as $part) {
            if ($beforePage !== null) {
                $beforePage($part);
            }
            $page += $this->fingerprintsOf($this->merged(
                $storeIds,
                $objectType,
                fn (StoreInterface $store) => $this->entries($store, $objectType, $part)
            ));
        }

        return $page;
    }

    /**
     * IDs of the next products in the store views' websites, ascending.
     *
     * @param int[] $storeIds
     * @return int[]
     */
    private function productIdsAfter(array $storeIds, int $lastId, int $pageSize): array
    {
        $websiteIds = array_map(
            fn (int $storeId) => (int)$this->storeManager->getStore($storeId)->getWebsiteId(),
            $storeIds
        );
        $connection = $this->resource->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($this->resource->getTableName('catalog_product_website'), 'product_id')
                ->where('website_id IN (?)', array_values(array_unique($websiteIds)))
                ->where('product_id > ?', $lastId)
                ->order('product_id')
                ->limit($pageSize)
        ));
    }

    /**
     * Builds objects in each of the store views, as its storefront, and merges each object's
     * entries into the catalog's.
     *
     * @param int[] $storeIds
     * @param callable(StoreInterface): array $build a store view's entries, by `@id`
     * @return array<string, array{document: array, fingerprint: string}|array{error: string}|null>
     */
    private function merged(array $storeIds, string $objectType, callable $build): array
    {
        $byMarket = [];
        foreach ($storeIds as $storeId) {
            $byMarket[$this->config->marketKey($storeId)] = $this->inStore($storeId, $build);
        }
        $entries = [];
        foreach ($byMarket as $market => $storeEntries) {
            foreach ($storeEntries as $key => $entry) {
                $entries[$key][$market] = $entry;
            }
        }
        $none = array_fill_keys(array_keys($byMarket), null);

        // array_replace(), as array_merge() would renumber a numeric market key.
        return array_map(
            fn (array $objectEntries) => $this->catalogDocument->merge(
                $objectType,
                array_replace($none, $objectEntries)
            ),
            $entries
        );
    }

    private function storeCode(int $storeId): string
    {
        return (string)$this->storeManager->getStore($storeId)->getCode();
    }

    /**
     * @return array<string, array{id: ?string, fingerprint: ?string}> objects that belong in the
     *     catalog, with their `@id` and fingerprint; both null for one that failed to build
     */
    private function fingerprintsOf(array $entries): array
    {
        $fingerprints = [];
        foreach ($entries as $key => $entry) {
            if ($entry !== null) {
                $fingerprints[$key] = [
                    'id' => $entry['document']['@id'] ?? null,
                    'fingerprint' => $entry['fingerprint'] ?? null,
                ];
            }
        }

        return $fingerprints;
    }

    /** Categories and brand labels are read again on every run, so a change is never missed. */
    private function resetCaches(): void
    {
        $this->categoryPaths = [];
        $this->categoryUrls = [];
        $this->brandLabels = [];
        $this->sentCategoryIds = [];
        $this->pageOptions = [];
    }

    /**
     * Runs the callback as the storefront of a store view, so prices, URLs and translations
     * come out as a guest customer there sees them.
     */
    private function inStore(int $storeId, callable $callback): mixed
    {
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return $callback($this->storeManager->getStore($storeId));
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    // ---- products ------------------------------------------------------------------------

    /**
     * @param int[] $ids
     */
    private function products(StoreInterface $store, array $ids): array
    {
        $result = array_fill_keys(array_map(fn (int $id) => 'product/' . $id, $ids), null);
        if ($ids === []) {
            return $result;
        }
        $collection = $this->productCollection($store)->addAttributeToFilter('entity_id', ['in' => $ids]);
        try {
            $products = $collection->getItems();
            $parents = $this->productParents->joined($store, $products, ['*'], true);
        } catch (\Throwable $e) {
            // Reported on every product asked for: left out, they would be deleted.
            return array_fill_keys(array_keys($result), $this->errorEntry($e));
        }

        return array_merge($result, $this->renderProducts($store, $collection, $products, $parents));
    }

    private function productCollection(StoreInterface $store): ProductCollection
    {
        return $this->productCollectionFactory->create()
            ->setStoreId((int)$store->getId())
            ->addStoreFilter($store)
            ->addAttributeToSelect('*')
            ->addUrlRewrite()
            ->setOrder('entity_id', 'ASC');
    }

    /**
     * @param Product[] $products the collection's items
     * @param array<int, Product> $parents child ID => the parent it joins
     */
    private function renderProducts(
        StoreInterface $store,
        ProductCollection $collection,
        array $products,
        array $parents
    ): array {
        try {
            $labels = $this->labels->forProducts($store, array_map('intval', array_keys($products)));
            // Read for the whole page, rather than by each product as its document is built.
            $collection->addCategoryIds();
            $this->productPrice->read($store, $collection);
            $this->stock->read($store, $products);
            $this->pageOptions = $this->optionsOf($products);
        } catch (\Throwable $e) {
            $this->forgetPage();
            // Reported on every product of the page: sent without what failed to be read, they would change.
            $error = $this->errorEntry($e);

            return array_fill_keys(array_map(fn ($id) => 'product/' . $id, array_keys($products)), $error);
        }

        try {
            return $this->renderPage($store, $products, $parents, $labels);
        } finally {
            $this->forgetPage();
        }
    }

    /**
     * @param Product[] $products
     * @param array<int, Product> $parents child ID => the parent it joins
     * @param array<int, string[]> $labels
     */
    private function renderPage(
        StoreInterface $store,
        array $products,
        array $parents,
        array $labels
    ): array {
        $result = [];
        $documents = [];
        foreach ($products as $product) {
            $id = 'product/' . $product->getId();
            $parent = $parents[(int)$product->getId()] ?? null;
            try {
                if ($this->exclusionReason($product, $parent) === null) {
                    $documents[(int)$product->getId()] = $this->productDocument(
                        $store,
                        $product,
                        $parent,
                        $labels[(int)$product->getId()] ?? []
                    );
                }
                $result[$id] = null;
            } catch (\Throwable $e) {
                // A failing product (often a third-party extension) is reported, never left out:
                // left out, the reconciliation would delete it.
                $result[$id] = $this->errorEntry($e);
            }
        }
        // Priced as each customer group once the guest documents are built, which they never affect.
        $groupPrices = $this->groupPricesOf($store, array_intersect_key($products, $documents));
        foreach ($documents as $productId => $document) {
            $prices = $groupPrices[$productId] ?? [];
            $result['product/' . $productId] = $prices instanceof \Throwable
                ? $this->errorEntry($prices)
                : $this->entry($this->withGroupPrices($document, $prices));
        }

        return $result;
    }

    /**
     * The price of each product for each customer group (GroupPrices), or the error it failed with;
     * none while the setting sends no customer group prices.
     *
     * @param array<int, Product> $products product ID => product
     * @return array<int, array<int, float>|\Throwable> product ID => group ID => price, or error
     */
    private function groupPricesOf(StoreInterface $store, array $products): array
    {
        if (!$this->config->isGroupPricesEnabled()) {
            return [];
        }
        try {
            return $this->groupPrices->prices($store, $products);
        } catch (\Throwable $e) {
            // Reported on every product of the page: sent without them, they would change.
            return array_fill_keys(array_keys($products), $e);
        }
    }

    /** What was read for a page is not kept for the next one. */
    private function forgetPage(): void
    {
        $this->pageOptions = [];
        $this->productPrice->forget();
        $this->stock->forget();
    }

    /**
     * The document with the customer groups' price lists right after its own prices: an object of
     * group IDs, also when they run 0, 1, 2…
     *
     * @param array<int, float> $groupPrices group ID => price
     */
    private function withGroupPrices(array $document, array $groupPrices): array
    {
        if ($groupPrices === []) {
            return $document;
        }
        $position = array_search('currency', array_keys($document), true) + 1;

        return array_slice($document, 0, $position, true) + [PriceGroups::FIELD => (object)$groupPrices]
            + array_slice($document, $position, null, true);
    }

    /**
     * The document of a product that belongs in this store view's search.
     *
     * @param string[] $labels
     */
    private function productDocument(StoreInterface $store, Product $product, ?Product $parent, array $labels): array
    {
        $url = $this->productUrl($product, $parent);
        $document = [
            '@id' => 'product/' . $this->productIdentity($product, $this->identityUrl($product, $parent, $url)),
            '@type' => 'product',
            '@title' => (string)$product->getName(),
        ];
        $categories = $this->productCategories($store, $product);
        if ($categories !== []) {
            $document['@category'] = $categories;
        }
        $brand = $this->brand($store, $product);
        if ($brand !== null) {
            $document['@brand'] = 'brand/' . $brand['id'];
        }
        $document += $this->groupSlots($product, $parent, $url);
        $document['url'] = $url;
        $image = $this->imageLink($store, $product);
        if ($image !== null) {
            $document['image_link'] = $image;
        }
        $document['sku'] = (string)$product->getSku();
        // As a guest sees them; the prices of customer groups are added after `currency`.
        $document += $this->productPrice->fields($product);
        $document['currency'] = (string)$store->getCurrentCurrencyCode();
        $document += $this->stock->of((string)$product->getSku(), (string)$product->getTypeId(), $store);
        if ($brand !== null) {
            $document['brand'] = $brand['name'];
        }
        if ($labels !== []) {
            $document['labels'] = $labels;
        }

        return $document + $this->attributes($product);
    }

    /**
     * `@group_id` and `@group_primary`: a configurable, grouped or bundle product is the primary
     * of its group, a product that joins a parent its member; any other product has neither.
     *
     * @return array{'@group_id'?: string, '@group_primary'?: bool}
     */
    private function groupSlots(Product $product, ?Product $parent, string $url): array
    {
        if (in_array($product->getTypeId(), ProductParents::TYPES, true)) {
            return ['@group_id' => $this->productIdentity($product, $url), '@group_primary' => true];
        }
        if ($parent !== null) {
            return [
                '@group_id' => $this->productIdentity($parent, (string)$parent->getProductUrl()),
                '@group_primary' => false,
            ];
        }

        return [];
    }

    /**
     * Why the product does not belong in this store view's search, or null when it does: it
     * must be enabled and shown in search on its own, or join a parent (ProductParents), which
     * is. The collection has already left out products outside the store view's website.
     */
    private function exclusionReason(Product $product, ?Product $parent): ?string
    {
        if ((int)$product->getStatus() !== Status::STATUS_ENABLED) {
            return 'Disabled in this store view';
        }
        if ($this->productParents->isSearchable($product) || $parent !== null) {
            return null;
        }

        return (int)$product->getVisibility() === Visibility::VISIBILITY_IN_CATALOG
            ? 'Visible in the catalog only, and not a part of a product shown in search'
            : 'Not visible individually, and not a part of a product shown in search';
    }

    /**
     * The storefront URL. A variant not visible on its own has no URL of its own (Magento would
     * return an internal catalog/product/view one), so it gets its parent's URL; a configurable
     * product's variant with its options as `#{attribute code}={option ID}&…`, the form Luigi's Box
     * identifies such variants by, so a shop moving to Luigi's Box AI keeps its variants' URL
     * identities.
     */
    private function productUrl(Product $product, ?Product $parent): string
    {
        if ($parent === null || (int)$product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE) {
            return (string)$product->getProductUrl();
        }
        if ($parent->getTypeId() !== Configurable::TYPE_CODE) {
            return (string)$parent->getProductUrl();
        }
        $options = [];
        foreach ($this->configurable->getConfigurableAttributes($parent) as $attribute) {
            $code = $attribute->getProductAttribute()->getAttributeCode();
            $optionId = $product->getData($code);
            if ($optionId !== null && $optionId !== '' && !is_array($optionId)) {
                $options[$code] = (string)$optionId;
            }
        }

        return (string)$parent->getProductUrl() . ($options === [] ? '' : '#' . http_build_query($options));
    }

    /**
     * The URL the product's URL identity is made from: its storefront URL, but for a hidden part
     * of a grouped or bundle product, which shares its parent's URL, that URL with
     * `#childsku={SKU}`, Luigi's Box's form, so it keeps an identity of its own.
     */
    private function identityUrl(Product $product, ?Product $parent, string $url): string
    {
        if ($parent === null
            || $parent->getTypeId() === Configurable::TYPE_CODE
            || (int)$product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE
        ) {
            return $url;
        }

        return $url . '#' . http_build_query(['childsku' => (string)$product->getSku()]);
    }

    /**
     * References to the product's categories that the catalog holds: under this store view's
     * root, root excluded, with their whole branch active.
     *
     * @return string[]
     */
    private function productCategories(StoreInterface $store, Product $product): array
    {
        $sent = $this->sentCategoryIds($store);
        $refs = [];
        foreach ($product->getCategoryIds() as $categoryId) {
            if (isset($sent[(string)$categoryId])) {
                $refs[] = $this->categoryRef($store, (string)$categoryId);
            }
        }
        sort($refs);

        return $refs;
    }

    // ---- identity --------------------------------------------------------------------------

    /**
     * The product's identity without the `product/` prefix, per the identity setting:
     * Magento's ID for new shops; the SKU or the relative URL for shops moving from Luigi's Box to
     * Luigi's Box AI, which must match the identities Luigi's Box has for them.
     */
    private function productIdentity(Product $product, string $url): string
    {
        return match ($this->config->identityMode()) {
            Config::IDENTITY_URL => $this->relativeUrl($url) ?? (string)$product->getId(),
            Config::IDENTITY_SKU => (string)$product->getSku(),
            default => (string)$product->getId(),
        };
    }

    /**
     * A category reference. With the URL or SKU identity a category is identified by its relative
     * URL, as Luigi's Box identifies categories by URL whatever the product identity.
     */
    private function categoryRef(StoreInterface $store, string $categoryId): string
    {
        if ($this->config->identityMode() === Config::IDENTITY_ID) {
            return 'category/' . $categoryId;
        }
        $url = $this->categoryUrls($store)[$categoryId] ?? '';

        return 'category/' . ($this->relativeUrl($url) ?? $categoryId);
    }

    /**
     * The path of a URL with its query and fragment, as Luigi's Box identifies objects by URL:
     * `https://example.com/bag.html#color=49` becomes `/bag.html#color=49`.
     */
    private function relativeUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        try {
            $uri = new LaminasUri($url);
        } catch (\Laminas\Uri\Exception\ExceptionInterface $e) {
            return null;
        }
        // The path, query and fragment as the storefront built them; nothing is rewritten per shop.
        return ($uri->getPath() ?: '/')
            . ($uri->getQuery() !== null ? '?' . $uri->getQuery() : '')
            . ($uri->getFragment() !== null ? '#' . $uri->getFragment() : '');
    }

    /**
     * Storefront URLs of every category under the store view's root.
     *
     * @return array<string, string> category ID => URL
     */
    private function categoryUrls(StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        if (!isset($this->categoryUrls[$storeId])) {
            $this->categoryUrls[$storeId] = [];
            $collection = $this->categoryCollectionFactory->create()
                ->setStoreId($storeId)
                ->addAttributeToSelect(['url_key', 'url_path'])
                ->addUrlRewriteToResult()
                ->addIdFilter(array_map('intval', array_keys($this->categoryPathsUnder($store))));
            foreach ($collection as $category) {
                $this->categoryUrls[$storeId][(string)$category->getId()] = (string)$category->getUrl();
            }
        }

        return $this->categoryUrls[$storeId];
    }

    /**
     * The product's brand from the brand or manufacturer attribute: its option ID (for the
     * `brand/{id}` reference) and its label. An option without a label in this store view has
     * no brand document, so the product names none.
     *
     * @return array{id: string, name: string}|null
     */
    private function brand(StoreInterface $store, Product $product): ?array
    {
        foreach (self::BRAND_ATTRIBUTES as $code) {
            $optionId = $product->getData($code);
            if ($optionId === null || $optionId === '' || is_array($optionId)) {
                continue;
            }
            // From the store view's own labels: the attribute's shared source answers in whichever
            // store view read it last.
            $label = $this->brandLabels($store)[(string)$optionId] ?? '';

            return $label === '' ? null : ['id' => (string)$optionId, 'name' => $label];
        }

        return null;
    }

    /** The absolute URL of the product's main image, or null when it has none. */
    private function imageLink(StoreInterface $store, Product $product): ?string
    {
        $file = (string)$product->getData('image');
        if ($file === '' || $file === 'no_selection') {
            // A hidden variant without an image of its own is sent without one, too.
            return null;
        }

        return rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/') . '/catalog/product/' . ltrim($file, '/');
    }

    /**
     * Every other attribute with a value, as text in the store view's language ("Cotton", not
     * 5482), sorted by code so the fingerprint is stable. Multi-select attributes are always a
     * list, even with one value: a field keeps the type of its first value. HTML is
     * sent as plain text.
     *
     * An attribute the storefront shows or uses (on the product page or in listings, in search,
     * in filters or for sorting) is a public field; any other is `private:{code}`, which browsers never get.
     *
     * @return array<string, string|string[]>
     */
    private function attributes(Product $product): array
    {
        $attributes = [];
        foreach ($product->getAttributes() as $code => $attribute) {
            if ($this->isSkipped($code)) {
                continue;
            }
            $value = $product->getData($code);
            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }
            $field = $this->isShownOnStorefront($attribute) ? $code : self::PRIVATE_PREFIX . $code;
            $input = $attribute->getFrontendInput();
            if ($input === 'multiselect' && $attribute->usesSource()) {
                $text = $this->optionText($product, $code);
                $raw = is_array($text) ? $text : [$text ?: $value];
                $values = array_values(array_filter(array_map(fn ($v) => trim((string)$v), $raw)));
                if ($values !== []) {
                    $attributes[$field] = $values;
                }
                continue;
            }
            if (in_array($input, ['select', 'boolean'], true) && $attribute->usesSource()) {
                $text = $this->optionText($product, $code);
                $value = $text === false || is_array($text) ? $value : $text;
            } elseif (in_array($input, self::HTML_INPUTS, true) || $attribute->getIsHtmlAllowedOnFront()) {
                $value = $this->plainText->of((string)$value);
            }
            // Always a string for other attributes, for the same reason.
            $value = trim((string)$value);
            if ($value !== '') {
                $attributes[$field] = $value;
            }
        }
        ksort($attributes);

        return $attributes;
    }

    /**
     * The options the products' select and multi-select attributes have, read with one query per
     * attribute, for those whose labels come from Magento's own option table source (any other
     * source, or one with plugins, is asked per product).
     *
     * @param Product[] $products
     * @return array<string, array<int, array{value: mixed, label: mixed}>> attribute code => options
     */
    private function optionsOf(array $products): array
    {
        $sources = [];
        $optionIds = [];
        foreach ($products as $product) {
            foreach ($product->getAttributes() as $code => $attribute) {
                if (!in_array($attribute->getFrontendInput(), ['select', 'boolean', 'multiselect'], true)
                    || $this->isSkipped($code)
                    || !$attribute->usesSource()
                ) {
                    continue;
                }
                $value = $product->getData($code);
                if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                    continue;
                }
                // The source Product::getAttributeText() asks.
                $source = $product->getResource()->getAttribute($code)->getSource();
                if (get_class($source) !== OptionTable::class) {
                    continue;
                }
                $sources[$code] = $source;
                foreach (explode(',', (string)$value) as $optionId) {
                    $optionIds[$code][$optionId] = true;
                }
            }
        }
        $options = [];
        foreach ($sources as $code => $source) {
            $options[$code] = $source->getSpecificOptions(array_keys($optionIds[$code]), false);
        }

        return $options;
    }

    /**
     * What Product::getAttributeText() returns, from the options read for the page when there are
     * any: Magento's option table source matches the value against them as here.
     *
     * @return string|string[]|false
     */
    private function optionText(Product $product, string $code): mixed
    {
        if (!isset($this->pageOptions[$code])) {
            return $product->getAttributeText($code);
        }
        $value = $product->getData($code);
        if (is_string($value) && str_contains($value, ',')) {
            $values = explode(',', $value);
            $labels = [];
            foreach ($this->pageOptions[$code] as $option) {
                if (in_array($option['value'], $values)) {
                    $labels[] = $option['label'];
                }
            }

            return $labels;
        }
        foreach ($this->pageOptions[$code] as $option) {
            if ($option['value'] == $value) {
                return $option['label'];
            }
        }

        return false;
    }

    /** Whether a product's value of the attribute is sent as a public field named by its code. */
    public function isSentUnderItsCode(AbstractAttribute $attribute): bool
    {
        return !$this->isSkipped((string)$attribute->getAttributeCode()) && $this->isShownOnStorefront($attribute);
    }

    /** Whether the attribute is left out of a product's attributes (SKIPPED_ATTRIBUTES, or a brand). */
    private function isSkipped(string $code): bool
    {
        return in_array($code, self::SKIPPED_ATTRIBUTES, true) || in_array($code, self::BRAND_ATTRIBUTES, true);
    }

    private function isShownOnStorefront(AbstractAttribute $attribute): bool
    {
        return (bool)$attribute->getIsVisibleOnFront()
            || (bool)$attribute->getIsSearchable()
            || (bool)$attribute->getIsFilterable()
            || (bool)$attribute->getIsFilterableInSearch()
            || (bool)$attribute->getUsedForSortBy()
            || (bool)$attribute->getUsedInProductListing();
    }

    // ---- brands --------------------------------------------------------------------------

    /**
     * Brand documents for options of the brand and manufacturer attributes; an option that no
     * longer exists, or has no label, maps to null (delete).
     *
     * @param int[] $ids
     */
    private function brands(StoreInterface $store, array $ids): array
    {
        $labels = $this->brandLabels($store);
        $result = [];
        foreach ($ids as $id) {
            $label = $labels[(string)$id] ?? '';
            $document = $label === '' ? null : ['@id' => 'brand/' . $id, '@type' => 'brand', '@title' => $label];
            $result['brand/' . $id] = $this->entry($document);
        }

        return $result;
    }

    /**
     * Option IDs of the brands that products the catalog holds use: enabled in this store view,
     * in its website, and shown in search or joining a parent (ProductParents), as their documents
     * decide. A product's brand is read as brand() reads it: its brand, or its manufacturer when it
     * has none. A brand is sent only when a product references it. Products not shown in
     * search are read $pageSize at a time.
     *
     * @return string[]
     */
    private function usedBrandIds(StoreInterface $store, int $pageSize): array
    {
        $codes = array_values(array_filter(
            self::BRAND_ATTRIBUTES,
            fn (string $code) => (bool)$this->eavConfig->getAttribute(Product::ENTITY, $code)->getId()
        ));
        if ($codes === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $storeId = (int)$store->getId();
        $select = $connection->select()
            ->from(['product' => $this->resource->getTableName('catalog_product_entity')], [])
            ->join(
                ['website' => $this->resource->getTableName('catalog_product_website')],
                $connection->quoteInto(
                    'website.product_id = product.entity_id AND website.website_id = ?',
                    (int)$store->getWebsiteId()
                ),
                []
            );
        if ($linkField !== 'entity_id') {
            // Adobe Commerce keeps a row per scheduled version; only the one in effect now counts.
            $select->where('product.created_in <= UNIX_TIMESTAMP()')->where('product.updated_in > UNIX_TIMESTAMP()');
        }
        $status = $this->joinValue($select, 'status', $linkField, $storeId);
        $visibility = $this->joinValue($select, 'visibility', $linkField, $storeId);
        $values = array_map(
            fn (string $code) => 'NULLIF(' . $this->joinValue($select, $code, $linkField, $storeId) . ", '')",
            $codes
        );
        $value = count($values) === 1 ? $values[0] : 'COALESCE(' . implode(', ', $values) . ')';
        $parts = $connection->select()
            ->from(['relation' => $this->resource->getTableName('catalog_product_relation')], 'child_id')
            ->join(
                ['parent' => $this->resource->getTableName('catalog_product_entity')],
                "parent.$linkField = relation.parent_id",
                []
            )
            ->where('parent.type_id IN (?)', ProductParents::TYPES);
        $select->where("$status = ?", Status::STATUS_ENABLED)->where("$value IS NOT NULL");
        // A product without a visibility is not shown in search, as its document decides.
        $hidden = (clone $select)
            ->where("($visibility NOT IN (?) OR $visibility IS NULL)", ProductParents::SEARCHABLE_VISIBILITY)
            ->where("product.entity_id IN ($parts)");
        $select->where("$visibility IN (?)", ProductParents::SEARCHABLE_VISIBILITY)
            ->distinct()
            ->columns(['value' => new \Zend_Db_Expr($value)]);
        $ids = array_map('strval', $connection->fetchCol($select));
        // A product not shown in search counts when it joins a parent; only those of brands not yet
        // found are read, a page at a time.
        $hidden->columns(['entity_id' => 'product.entity_id', 'value' => new \Zend_Db_Expr($value)])
            ->order('product.entity_id')
            ->limit($pageSize);
        $lastId = 0;
        do {
            $page = (clone $hidden)->where('product.entity_id > ?', $lastId);
            if ($ids !== []) {
                $page->where("$value NOT IN (?)", array_map('intval', array_unique($ids)));
            }
            $brandByProduct = $connection->fetchPairs($page);
            foreach ($this->joiningParents($store, array_keys($brandByProduct)) as $productId) {
                $ids[] = (string)$brandByProduct[$productId];
            }
            $lastId = $brandByProduct === [] ? $lastId : max(array_keys($brandByProduct));
        } while (count($brandByProduct) === $pageSize);

        return array_values(array_unique($ids));
    }

    /**
     * Those of the products that join a parent (ProductParents) in this store view; one outside its
     * website is left out.
     *
     * @param int[] $productIds
     * @return int[]
     */
    private function joiningParents(StoreInterface $store, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $products = $this->productCollectionFactory->create()
            ->setStoreId((int)$store->getId())
            ->addStoreFilter($store)
            ->addAttributeToSelect(['status', 'visibility'])
            ->addIdFilter($productIds)
            ->getItems();

        return array_keys($this->productParents->joined($store, $products, []));
    }

    /**
     * Joins a product attribute's value in this store view, falling back to its default value;
     * returns the expression that reads it.
     */
    private function joinValue(Select $select, string $code, string $linkField, int $storeId): string
    {
        $connection = $this->resource->getConnection();
        $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
        $table = $attribute->getBackendTable();
        $attributeId = (int)$attribute->getId();
        foreach (["{$code}_default" => 0, "{$code}_store" => $storeId] as $alias => $scope) {
            $select->joinLeft(
                [$alias => $table],
                "$alias.$linkField = product.$linkField"
                . $connection->quoteInto(" AND $alias.attribute_id = ?", $attributeId)
                . $connection->quoteInto(" AND $alias.store_id = ?", $scope),
                []
            );
        }

        return "IFNULL({$code}_store.value, {$code}_default.value)";
    }

    /**
     * Labels of every brand option in the store view's language.
     *
     * @return array<string, string> option ID => label
     */
    private function brandLabels(StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        if (isset($this->brandLabels[$storeId])) {
            return $this->brandLabels[$storeId];
        }
        $labels = [];
        foreach (self::BRAND_ATTRIBUTES as $code) {
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
            if (!$attribute->getId() || !$attribute->usesSource()) {
                continue;
            }
            // The attribute is shared, so its store view is put back for whoever reads it next.
            $previousStoreId = $attribute->getStoreId();
            $attribute->setStoreId($storeId);
            try {
                foreach ($attribute->getSource()->getAllOptions(false) as $option) {
                    $labels[(string)$option['value']] = trim((string)$option['label']);
                }
            } finally {
                $attribute->setStoreId($previousStoreId);
            }
        }

        return $this->brandLabels[$storeId] = $labels;
    }

    // ---- articles --------------------------------------------------------------------------

    /**
     * @param int[] $ids
     */
    private function articles(StoreInterface $store, array $ids): array
    {
        try {
            return array_map(
                fn (?array $document) => $this->entry($document),
                $this->articles->documents($store, $ids)
            );
        } catch (\Throwable $e) {
            // Reported, never left out: left out, the reconciliation would delete the articles.
            $error = $this->errorEntry($e);

            return array_fill_keys(array_map(fn (int $id) => 'article/' . $id, $ids), $error);
        }
    }

    // ---- categories ----------------------------------------------------------------------

    /**
     * @param int[] $ids
     */
    private function categories(StoreInterface $store, array $ids): array
    {
        $result = array_fill_keys(array_map(fn (int $id) => 'category/' . $id, $ids), null);
        if ($ids === []) {
            return $result;
        }
        $collection = $this->categoryCollectionFactory->create()
            ->setStoreId((int)$store->getId())
            ->addAttributeToSelect(['name', 'is_active', 'include_in_menu', 'url_key', 'url_path'])
            ->addUrlRewriteToResult()
            ->addAttributeToFilter('entity_id', ['in' => $ids]);
        foreach ($collection as $category) {
            $id = 'category/' . $category->getId();
            try {
                $document = $this->categoryDocument($store, $category);
                $result[$id] = $this->entry($document);
            } catch (\Throwable $e) {
                $result[$id] = $this->errorEntry($e);
            }
        }

        return $result;
    }

    /**
     * The category's document, or null when it is outside this store view's root, or it or
     * any category above it is inactive.
     */
    private function categoryDocument(StoreInterface $store, Category $category): ?array
    {
        if (!isset($this->sentCategoryIds($store)[(string)$category->getId()])) {
            return null;
        }
        $rootId = (string)$store->getRootCategoryId();
        $document = [
            '@id' => $this->categoryRef($store, (string)$category->getId()),
            '@type' => 'category',
            '@title' => (string)$category->getName(),
        ];
        $parentId = (string)$category->getParentId();
        if ($parentId !== $rootId) {
            $document['@parent'] = [$this->categoryRef($store, $parentId)];
        }
        $document['url'] = (string)$category->getUrl();
        $document['include_in_menu'] = (bool)$category->getIncludeInMenu();

        return $document;
    }

    /**
     * Paths of every category under the store view's root, root itself excluded.
     *
     * @return array<string, string> category ID => path
     */
    private function categoryPathsUnder(StoreInterface $store): array
    {
        $rootId = (string)$store->getRootCategoryId();
        if (!isset($this->categoryPaths[$rootId])) {
            $collection = $this->categoryCollectionFactory->create()
                ->addAttributeToSelect('path')
                ->addPathFilter('^1/' . $rootId . '/');
            $this->categoryPaths[$rootId] = [];
            foreach ($collection as $category) {
                $this->categoryPaths[$rootId][(string)$category->getId()] = (string)$category->getPath();
            }
        }

        return $this->categoryPaths[$rootId];
    }

    /**
     * IDs of the categories the catalog holds: under the store view's root, with every category
     * from the root down to them active.
     *
     * @return array<string, true>
     */
    private function sentCategoryIds(StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        if (!isset($this->sentCategoryIds[$storeId])) {
            $rootId = (string)$store->getRootCategoryId();
            $active = $this->activeCategoryIds($store);
            $this->sentCategoryIds[$storeId] = [];
            foreach ($this->categoryPathsUnder($store) as $categoryId => $path) {
                $ids = explode('/', $path);
                $branch = array_slice($ids, array_search($rootId, $ids, true) + 1);
                foreach ($branch as $id) {
                    if (!isset($active[$id])) {
                        continue 2;
                    }
                }
                $this->sentCategoryIds[$storeId][(string)$categoryId] = true;
            }
        }

        return $this->sentCategoryIds[$storeId];
    }

    /**
     * IDs of categories active in this store view.
     *
     * @return array<string, true>
     */
    private function activeCategoryIds(StoreInterface $store): array
    {
        $collection = $this->categoryCollectionFactory->create()
            ->setStoreId((int)$store->getId())
            ->addAttributeToSelect('is_active')
            ->addAttributeToFilter('is_active', 1);

        return array_fill_keys(array_map('strval', $collection->getAllIds()), true);
    }

    /**
     * An object's entry when building it failed: the error's class and message.
     *
     * @return array{error: string}
     */
    private function errorEntry(\Throwable $e): array
    {
        return ['error' => get_class($e) . ': ' . $e->getMessage()];
    }

    /**
     * @return array{document: array}|null
     */
    private function entry(?array $document): ?array
    {
        return $document === null ? null : ['document' => $document];
    }
}
