<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Backend;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\ReconciliationState;
use LuigisboxAi\Integration\Model\SentObjects;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A store view's catalog, by an ID of the characters Luigi's Box gives catalog IDs (ID_PATTERN), as
 * in `lbc_8w3k2p`. Store views share one only when they can (Config::sharingProblem()). A
 * newly connected catalog gets a reconciliation as soon as possible
 * (RequestsReconciliationOnChange), and so do the catalogs when a store view's catalog ID is
 * cleared, as the store view leaves its catalog. Once anything was sent to a
 * catalog, a store view cannot leave it, by clearing or changing its catalog ID, while no other
 * active store view syncs it, the store view itself switched off or not: the catalog would no
 * longer be synced, and Luigi's Box would keep its products as last sent.
 */
class CatalogId extends RequestsReconciliationOnChange
{
    /** Letters, digits, `_` and `-`: what a token can be pre-authorized for. */
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,200}$/';

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Config $settings,
        private readonly StoreManagerInterface $storeManager,
        ReconciliationState $reconciliationState,
        private readonly SentObjects $sentObjects,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
    ) {
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $reconciliationState,
            $resource,
            $resourceCollection,
            $data
        );
    }

    public function beforeSave()
    {
        $catalogId = trim((string)$this->getValue());
        $this->setValue($catalogId);
        if ($catalogId !== '' && !preg_match(self::ID_PATTERN, $catalogId)) {
            throw new LocalizedException(__(
                'The catalog ID "%1" cannot be one Luigi\'s Box gave: catalog IDs hold only letters, digits, "_" '
                . 'and "-", as in lbc_8w3k2p.',
                $catalogId
            ));
        }
        $oldCatalogId = $this->settings->catalogId((int)$this->getScopeId());
        if ($oldCatalogId !== '' && $catalogId !== $oldCatalogId && $this->isLastInCatalog($oldCatalogId)
            && $this->sentObjects->hasAny($oldCatalogId)
        ) {
            throw new LocalizedException(__(
                'The catalog ID "%1" cannot be changed or cleared once the catalog has synced, as no other active '
                . 'store view syncs it: the catalog would no longer be synced, and Luigi\'s Box would keep showing its '
                . 'products, prices and stock as last sent. If you need to change it, contact Luigi\'s Box support.',
                $oldCatalogId
            ));
        }
        if ($catalogId !== '') {
            $storeIds = [(int)$this->getScopeId()];
            foreach ($this->storeManager->getStores() as $store) {
                if ((int)$store->getId() !== (int)$this->getScopeId()
                    && $this->settings->catalogId((int)$store->getId()) === $catalogId
                ) {
                    $storeIds[] = (int)$store->getId();
                }
            }
            $problem = $this->settings->sharingProblem($catalogId, $storeIds);
            if ($problem !== null) {
                throw new LocalizedException(__('%1. Give these store views catalogs of their own.', $problem));
            }
        }

        return parent::beforeSave();
    }

    public function afterSave()
    {
        if ($this->isValueChanged() && (string)$this->getValue() === '') {
            $this->requestOnCommit();
        }

        return parent::afterSave();
    }

    /** Whether no active store view other than this one syncs the catalog. */
    private function isLastInCatalog(string $catalogId): bool
    {
        $storeIds = $this->settings->catalogs()[$catalogId] ?? [];

        return array_diff($storeIds, [(int)$this->getScopeId()]) === [];
    }
}
