<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\Store;

/**
 * Asks for a reconciliation as soon as possible when a store view with a catalog ID is switched on
 * or off, or an active store view is deleted: a store view is synced only while active, so its
 * catalog gains or loses the store view's market, or the catalog starts or stops being synced. A
 * deleted store view's settings may already be gone, so its catalog ID is not asked for.
 *
 * Never throws into the save: a request that fails is recorded as a failed queuing run, and the
 * next scheduled reconciliation sends the change.
 */
class StoreViewChanged implements ObserverInterface
{
    private const DELETED = 'store_delete_commit_after';

    public function __construct(
        private readonly ReconciliationState $reconciliationState,
        private readonly Config $config,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $store = $event->getData('store');
        if (!$store instanceof Store) {
            return;
        }
        $deleted = $event->getName() === self::DELETED;
        $this->reconciliationState->safely(
            function () use ($store, $deleted) {
                if ($deleted ? (bool)$store->getData('is_active') : $this->switched($store)) {
                    $this->reconciliationState->requestNow();
                }
            },
            'the store view ' . $store->getCode() . ($deleted ? ' was deleted' : ' was switched on or off')
        );
    }

    /** Whether the save switched the store view on or off while it has a catalog ID. */
    private function switched(Store $store): bool
    {
        return (bool)$store->getOrigData('is_active') !== (bool)$store->getData('is_active')
            && $this->config->catalogId((int)$store->getId()) !== '';
    }
}
