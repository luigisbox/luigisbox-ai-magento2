<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Model\Config as CatalogConfig;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Store\Api\Data\StoreInterface;

/**
 * Prices of products in a store view's catalog for the customer the storefront runs as, as it
 * computes them now, as the price fields of the catalog's documents. Run as the customer, Magento's
 * price calculation applies everything that hooks into it, prices of single customers from pricing
 * extensions included.
 *
 * Only products the store view's search shows get a price: enabled, and visible in search or a
 * part of a parent (ProductParents) that is, as the catalog holds them. They are loaded with what
 * Magento loads of a product to show its price in a listing, and their tier prices for all at once.
 */
class CustomerPrices
{
    /** Products one request may ask about. */
    public const LIMIT = 50;

    public function __construct(
        private readonly SentObjects $sentObjects,
        private readonly Config $config,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly ProductPrice $productPrice,
        private readonly ProductParents $productParents,
        private readonly CatalogConfig $catalogConfig,
    ) {
    }

    /**
     * Prices of the products the store view's catalog holds under the given `@id`s; others are
     * left out.
     *
     * @param string[] $identities such as `product/123`
     * @return array<string, array<string, float>> `@id` => its price fields (ProductPrice::fields())
     */
    public function of(StoreInterface $store, array $identities): array
    {
        $objectIds = $this->sentObjects->objectIds(
            $this->config->catalogId((int)$store->getId()),
            Queue::TYPE_PRODUCT,
            $identities,
            $this->objectIdsOf($identities)
        );
        if ($objectIds === []) {
            return [];
        }
        $collection = $this->enabled(
            $store,
            array_values($objectIds),
            array_merge($this->catalogConfig->getProductAttributes(), ['status', 'visibility'])
        );
        $products = $this->shown($store, $collection->getItems());
        $this->productPrice->read($store, $collection);
        $prices = [];
        foreach ($objectIds as $identity => $objectId) {
            if (isset($products[$objectId])) {
                $prices[$identity] = $this->productPrice->fields($products[$objectId]);
            }
        }

        return $prices;
    }

    /**
     * The products the store view's search shows: visible in search, or a part that joins a
     * parent (ProductParents).
     *
     * @param array<int, Product> $products product ID => product
     * @return array<int, Product>
     */
    private function shown(StoreInterface $store, array $products): array
    {
        $hidden = array_filter($products, fn (Product $product) => !$this->productParents->isSearchable($product));
        $joined = $this->productParents->joined($store, $hidden, []);

        return array_filter(
            $products,
            fn (int $productId) => !isset($hidden[$productId]) || isset($joined[$productId]),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * The products enabled in the store view and in its website.
     *
     * @param int[] $productIds
     * @param string[] $attributes what to load of them
     */
    private function enabled(StoreInterface $store, array $productIds, array $attributes): ProductCollection
    {
        return $this->productCollectionFactory->create()
            ->setStoreId((int)$store->getId())
            ->addStoreFilter($store)
            ->addAttributeToSelect($attributes)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addIdFilter($productIds);
    }

    /**
     * The product IDs the `@id`s name, when products are identified by Magento's ID; null when
     * the `@id` does not tell (URL or SKU identity).
     *
     * @param string[] $identities
     * @return int[]|null
     */
    private function objectIdsOf(array $identities): ?array
    {
        if ($this->config->identityMode() !== Config::IDENTITY_ID) {
            return null;
        }
        $objectIds = [];
        foreach ($identities as $identity) {
            if (preg_match('~^product/(\d+)$~', $identity, $match)) {
                $objectIds[] = (int)$match[1];
            }
        }

        return $objectIds;
    }
}
