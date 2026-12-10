<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Asks for a reconciliation when a customer group is saved or deleted: every product's price lists
 * (`b2b:price_lists_<market key>`) may gain or lose the group, and a group's tax class changes what
 * the group pays.
 * The reconciliation sends the products whose documents changed, rather than queuing every product.
 *
 * Never throws into the save: a missed request is caught by the next scheduled reconciliation.
 */
class CustomerGroupChanged implements ObserverInterface
{
    public function __construct(
        private readonly ReconciliationState $reconciliationState,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $this->reconciliationState->requestSafely('a customer group changed');
    }
}
