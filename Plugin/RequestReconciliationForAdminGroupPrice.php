<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Customer\Controller\Adminhtml\Group\Save as GroupSave;

/**
 * Asks for a reconciliation when the admin saves a customer group with MageDelight Price Per
 * Customer's group price, which MageDelight saves itself after the group: when only that price
 * changed, the group's own events do not fire.
 *
 * Never throws into the save: a missed request is caught by the next scheduled reconciliation.
 */
class RequestReconciliationForAdminGroupPrice
{
    /** The fields MageDelight adds to the customer group form, and saves only when both are sent. */
    private const GROUP_PRICE_FIELDS = ['value', 'price_type'];

    public function __construct(
        private readonly ReconciliationState $reconciliationState,
    ) {
    }

    public function afterExecute(GroupSave $subject, $result)
    {
        foreach (self::GROUP_PRICE_FIELDS as $field) {
            if ($subject->getRequest()->getPost($field) === null) {
                return $result;
            }
        }
        $this->reconciliationState->requestSafely(RequestReconciliationForMageDelightGroupPrices::CHANGE);

        return $result;
    }
}
