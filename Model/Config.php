<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The connection to Luigi's Box AI and the catalog of each store view, as set in the admin. Store
 * views of one language may share a catalog; each is a market of it, named by its market key.
 */
class Config
{
    public const IDENTITY_ID = 'id';
    public const IDENTITY_URL = 'url';
    public const IDENTITY_SKU = 'sku';
    public const CATALOG_ID_PATH = 'luigisbox_ai/connection/catalog_id';
    public const MARKET_KEY_PATH = 'luigisbox_ai/connection/market_key';
    /** A market key: lowercase letters, digits and underscores. */
    public const MARKET_KEY_PATTERN = '/^[a-z0-9_]+$/';
    public const TOKEN_ENDPOINT_PATH = 'luigisbox_ai/storefront/token_endpoint';
    public const GROUP_PRICES_PATH = 'luigisbox_ai/sync/group_prices';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager,
        private readonly CatalogDocument $catalogDocument,
    ) {
    }

    public function isConnected(): bool
    {
        return $this->apiUrl() !== '' && $this->authUrl() !== ''
            && $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    /** The Luigi's Box AI API, e.g. https://api.eu1.luigisbox.ai */
    public function apiUrl(): string
    {
        return $this->url('luigisbox_ai/connection/api_url');
    }

    /** The Luigi's Box AI auth host, e.g. https://auth.eu1.luigisbox.ai */
    public function authUrl(): string
    {
        return $this->url('luigisbox_ai/connection/auth_url');
    }

    public function clientId(): string
    {
        return trim((string)$this->scopeConfig->getValue('luigisbox_ai/connection/client_id'));
    }

    public function clientSecret(): string
    {
        $secret = (string)$this->scopeConfig->getValue('luigisbox_ai/connection/client_secret');

        return trim($this->encryptor->decrypt($secret));
    }

    /** The catalog a store view syncs to, or '' when it is not synced. */
    public function catalogId(int $storeId): string
    {
        return trim((string)$this->scopeConfig->getValue(
            self::CATALOG_ID_PATH,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /** The key of the store view's market in its catalog, or '' when none is set. */
    public function marketKey(int $storeId): string
    {
        return trim((string)$this->scopeConfig->getValue(
            self::MARKET_KEY_PATH,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * The active store views synced to each catalog, in Magento's store order (sort order, then
     * ID): the first is the catalog's primary store view. Store views without a catalog, or
     * switched off, are not synced.
     *
     * @return array<string, int[]> catalog ID => store IDs
     */
    public function catalogs(): array
    {
        $stores = array_filter(
            $this->storeManager->getStores(),
            fn ($store) => $store->isActive() && $this->catalogId((int)$store->getId()) !== ''
        );
        usort($stores, fn ($a, $b) => [(int)$a->getSortOrder(), (int)$a->getId()]
            <=> [(int)$b->getSortOrder(), (int)$b->getId()]);
        $catalogs = [];
        foreach ($stores as $store) {
            $catalogs[$this->catalogId((int)$store->getId())][] = (int)$store->getId();
        }

        return $catalogs;
    }

    /**
     * The store views' codes, joined with commas.
     *
     * @param int[] $storeIds
     */
    public function storeCodes(array $storeIds): string
    {
        return implode(', ', array_map(
            fn (int $storeId) => (string)$this->storeManager->getStore($storeId)->getCode(),
            $storeIds
        ));
    }

    /**
     * Why the catalog cannot be synced from its store views, or null when it can: each needs a
     * market key of its own (marketKeyProblem()), and they must be able to share it
     * (sharingProblem()).
     *
     * @param int[] $storeIds
     */
    public function catalogProblem(string $catalogId, array $storeIds): ?string
    {
        return $this->marketKeyProblem($catalogId, $storeIds) ?? $this->sharingProblem($catalogId, $storeIds);
    }

    /**
     * Why the store views' market keys do not name their markets in the catalog, or null when they
     * do: every store view has one, in the format of MARKET_KEY_PATTERN, no two share one, and no
     * two name the same field (marketKeyClash()).
     *
     * @param int[] $storeIds
     */
    private function marketKeyProblem(string $catalogId, array $storeIds): ?string
    {
        $byKey = [];
        foreach ($storeIds as $storeId) {
            $key = $this->marketKey($storeId);
            if ($key === '') {
                return sprintf(
                    'Store view %s of catalog %s has no market key; set one next to its catalog ID',
                    $this->storeCodes([$storeId]),
                    $catalogId
                );
            }
            if (!preg_match(self::MARKET_KEY_PATTERN, $key)) {
                return sprintf(
                    'Store view %s has the market key "%s"; a market key is lowercase letters, digits and '
                    . 'underscores',
                    $this->storeCodes([$storeId]),
                    $key
                );
            }
            $byKey[$key][] = $storeId;
        }
        foreach ($byKey as $key => $keyStoreIds) {
            if (count($keyStoreIds) > 1) {
                return sprintf(
                    'Store views %s of catalog %s have the same market key "%s"; each needs its own',
                    $this->storeCodes($keyStoreIds),
                    $catalogId,
                    $key
                );
            }
        }
        $keys = array_map('strval', array_keys($byKey));
        foreach ($keys as $i => $key) {
            foreach (array_slice($keys, $i + 1) as $otherKey) {
                $field = $this->marketKeyClash($key, $otherKey);
                if ($field !== null) {
                    return sprintf(
                        'Store views %s of catalog %s have the market keys "%s" and "%s", which both name the '
                        . 'field %s; give one another market key, agreed with Luigi\'s Box support once the '
                        . 'catalog has synced',
                        $this->storeCodes([$byKey[$key][0], $byKey[$otherKey][0]]),
                        $catalogId,
                        $key,
                        $otherKey,
                        $field
                    );
                }
            }
        }

        return null;
    }

    /**
     * A field two markets' own values would both be sent as, or null when there is none: `price`
     * of market `old_de` and `price_old` of market `de` are both `price_old_de`.
     */
    public function marketKeyClash(string $marketKey, string $otherKey): ?string
    {
        $shared = array_intersect(
            $this->catalogDocument->marketFields($marketKey),
            $this->catalogDocument->marketFields($otherKey)
        );

        return $shared === [] ? null : reset($shared);
    }

    /**
     * Why the store views cannot share the catalog, or null when they can: a catalog has one
     * language, so they must have one, and they must identify products by Magento's ID, as the URL
     * and SKU identities name products or categories by URLs, which differ per store view.
     *
     * @param int[] $storeIds
     */
    public function sharingProblem(string $catalogId, array $storeIds): ?string
    {
        if (count($storeIds) < 2) {
            return null;
        }
        if ($this->identityMode() !== self::IDENTITY_ID) {
            return sprintf(
                'Store views %s share catalog %s, which needs the product identity Magento ID: the URL and '
                . 'SKU identities name products or categories by URLs, which differ per store view',
                $this->storeCodes($storeIds),
                $catalogId
            );
        }
        $languages = [];
        foreach ($storeIds as $storeId) {
            $locale = (string)$this->scopeConfig->getValue(
                DirectoryHelper::XML_PATH_DEFAULT_LOCALE,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
            // de_DE and de_AT are one language; zh_Hans_CN and zh_Hant_TW are not.
            $languages[preg_replace('/_([A-Z]{2}|\d{3})$/', '', $locale)][] = $this->storeCodes([$storeId])
                . " ($locale)";
        }
        if (count($languages) > 1) {
            return sprintf(
                'Store views of different languages share catalog %s: %s. A catalog has one language',
                $catalogId,
                implode(', ', array_merge(...array_values($languages)))
            );
        }

        return null;
    }

    /**
     * Whether the store view syncs to its catalog: it has one, the shop is connected, and the
     * catalog can be synced from its store views (catalogProblem()).
     */
    public function isStoreViewSynced(int $storeId): bool
    {
        $catalogId = $this->catalogId($storeId);

        return $catalogId !== ''
            && $this->isConnected()
            && $this->catalogProblem($catalogId, $this->catalogs()[$catalogId] ?? [$storeId]) === null;
    }

    /**
     * Whether customer group prices are on: products carry them (`b2b:price_lists_<market key>`)
     * and a logged-in customer's own prices are served; off by default, as a catalog takes them
     * only once Luigi's Box support has enabled them for it.
     */
    public function isGroupPricesEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::GROUP_PRICES_PATH);
    }

    /**
     * Whether the store view hands out tokens reading its catalog with a customer group's prices:
     * its own setting and the customer group prices are on. Off by default.
     */
    public function isTokenEndpointEnabled(int $storeId): bool
    {
        return $this->isGroupPricesEnabled()
            && $this->scopeConfig->isSetFlag(self::TOKEN_ENDPOINT_PATH, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * How products are identified: by Magento's ID (default), or by URL or SKU for shops
     * moving from Luigi's Box to Luigi's Box AI.
     */
    public function identityMode(): string
    {
        $mode = (string)$this->scopeConfig->getValue('luigisbox_ai/sync/identity');

        return in_array($mode, [self::IDENTITY_URL, self::IDENTITY_SKU], true) ? $mode : self::IDENTITY_ID;
    }

    private function url(string $path): string
    {
        return rtrim(trim((string)$this->scopeConfig->getValue($path)), '/');
    }
}
