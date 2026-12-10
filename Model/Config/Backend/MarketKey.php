<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Backend;

use LuigisboxAi\Integration\Model\CatalogDocument;
use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\DocumentBuilder;
use LuigisboxAi\Integration\Model\ReconciliationState;
use LuigisboxAi\Integration\Model\SentObjects;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A store view's market key: required when the store view has a catalog, lowercase letters, digits
 * and underscores (Config::MARKET_KEY_PATTERN), unique within the catalog, and naming no field
 * another market of the catalog names (Config::marketKeyClash()) and no product attribute sent under
 * its code (DocumentBuilder::isSentUnderItsCode()). It also names the store view's channel in
 * Luigi's Box, so once anything was sent to its catalog, a save does not change the key while the
 * store view stays in that catalog. A store view moved into another catalog takes a first key
 * there. A changed key sends the catalog again under its new field names, with a reconciliation as
 * soon as possible that replaces a blocked one in the catalog.
 */
class MarketKey extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Config $settings,
        private readonly StoreManagerInterface $storeManager,
        private readonly CatalogDocument $catalogDocument,
        private readonly EavConfig $eavConfig,
        private readonly DocumentBuilder $documentBuilder,
        private readonly ReconciliationState $reconciliationState,
        private readonly SentObjects $sentObjects,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        $this->validate();
        $oldKey = $this->getOldValue();
        $catalogId = $this->settings->catalogId((int)$this->getScopeId());
        $submittedCatalogId = $this->catalogId();
        // Moving the store view into another catalog gives it a first key there; clearing the catalog ID
        // in the same save does not unlock the key.
        $staysInCatalog = $submittedCatalogId === $catalogId || $submittedCatalogId === '';
        if ($oldKey !== '' && $this->getValue() !== $oldKey && $catalogId !== '' && $staysInCatalog
            && $this->sentObjects->hasAny($catalogId)
        ) {
            throw new LocalizedException(__(
                'The market key "%1" cannot be changed once catalog %2 has synced. It names this store view\'s '
                . 'fields and its channel in Luigi\'s Box: a change sends the whole catalog again under new names, '
                . 'and the store view\'s channel shows no products until it is updated. If you need to change it, '
                . 'contact Luigi\'s Box support.',
                $oldKey,
                $catalogId
            ));
        }

        return parent::beforeSave();
    }

    /**
     * Trims the market key and refuses one that breaks a rule of the class description other than
     * being fixed once the catalog has synced.
     *
     * @throws LocalizedException
     */
    public function validate(): void
    {
        $marketKey = trim((string)$this->getValue());
        $this->setValue($marketKey);
        $storeId = (int)$this->getScopeId();
        $catalogId = $this->catalogId();
        if ($marketKey === '' && $catalogId !== '') {
            throw new LocalizedException(__('A store view with a catalog needs a market key.'));
        }
        if ($marketKey !== '' && !preg_match(Config::MARKET_KEY_PATTERN, $marketKey)) {
            throw new LocalizedException(__(
                'The market key "%1" may contain only lowercase letters, digits and underscores.',
                $marketKey
            ));
        }
        if ($marketKey !== '' && $catalogId !== '') {
            foreach ($this->storeManager->getStores() as $store) {
                $otherId = (int)$store->getId();
                if ($otherId === $storeId || $this->settings->catalogId($otherId) !== $catalogId) {
                    continue;
                }
                $otherKey = $this->settings->marketKey($otherId);
                if ($otherKey === $marketKey) {
                    throw new LocalizedException(__(
                        'Store view %1 of catalog %2 already has the market key "%3"; each store view of a '
                        . 'catalog needs its own.',
                        (string)$store->getCode(),
                        $catalogId,
                        $marketKey
                    ));
                }
                $field = $otherKey === '' ? null : $this->settings->marketKeyClash($marketKey, $otherKey);
                if ($field !== null) {
                    throw new LocalizedException(__(
                        'The market key "%1" would send this store view\'s fields under the name %2, which the '
                        . 'market key "%3" of store view %4 gives its own; choose another.',
                        $marketKey,
                        $field,
                        $otherKey,
                        (string)$store->getCode()
                    ));
                }
            }
        }
        if ($marketKey !== '') {
            foreach ($this->catalogDocument->marketFields($marketKey) as $field) {
                $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $field);
                if ($attribute->getId() && $this->documentBuilder->isSentUnderItsCode($attribute)) {
                    throw new LocalizedException(__(
                        'The market key "%1" would send this store view\'s fields under the name %2, which is the '
                        . 'code of a product attribute the storefront shows; choose another.',
                        $marketKey,
                        $field
                    ));
                }
            }
        }
    }

    public function afterSave()
    {
        $catalogId = $this->catalogId();
        if ($this->isValueChanged() && (string)$this->getValue() !== '' && $catalogId !== '') {
            $oldKey = (string)$this->getOldValue();
            // After the commit, so the request is not saved in a transaction that outlives its lock.
            // One that fails is recorded, as the save has already committed.
            $this->_getResource()->addCommitCallback(fn () => $this->reconciliationState->safely(
                fn () => $this->requestResend($catalogId, $oldKey),
                'the market key of a store view of catalog ' . $catalogId . ' changed'
            ));
        }

        return parent::afterSave();
    }

    /**
     * Requests the reconciliation that sends the catalog again under a store view's new market key:
     * as soon as possible, replacing a blocked one in the catalog. A first key, on a newly mapped
     * store view, has nothing blocked to replace.
     */
    public function requestResend(string $catalogId, string $oldKey): void
    {
        if ($oldKey === '') {
            $this->reconciliationState->requestNow();
        } else {
            $this->reconciliationState->requestReplacing($catalogId);
        }
    }

    /** The catalog ID saved with it, or the one already saved when only the market key is set. */
    private function catalogId(): string
    {
        return trim((string)($this->getFieldsetDataValue('catalog_id')
            ?? $this->settings->catalogId((int)$this->getScopeId())));
    }
}
