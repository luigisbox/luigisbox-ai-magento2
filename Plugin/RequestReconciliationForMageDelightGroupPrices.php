<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\ReconciliationState;
use Magedelight\Customerprice\Api\CustomerGroupPriceRepositoryInterface;

/**
 * Asks for a reconciliation when MageDelight Price Per Customer's customer group price is saved or
 * deleted through its repository (REST and GraphQL), as it changes what the group pays for every
 * product. Prices of single customers are not in the catalog.
 *
 * Never throws into the save: a missed request is caught by the next scheduled reconciliation.
 */
class RequestReconciliationForMageDelightGroupPrices
{
    /** What changed, as a reconciliation is requested after it. */
    public const CHANGE = "MageDelight's customer group price changed";

    public function __construct(
        private readonly ReconciliationState $reconciliationState,
    ) {
    }

    public function afterSave(CustomerGroupPriceRepositoryInterface $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }

    public function afterDelete(CustomerGroupPriceRepositoryInterface $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }
}
