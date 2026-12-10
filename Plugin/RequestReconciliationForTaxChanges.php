<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\ReconciliationState;

/**
 * Asks for a reconciliation when a tax rule or tax rate is saved or deleted, in the admin or over
 * the API, or tax rates are imported from a CSV file: every price sent with or without tax may
 * change with it.
 *
 * Never throws into the save: a missed request is caught by the next scheduled reconciliation.
 */
class RequestReconciliationForTaxChanges
{
    /** What changed, as a reconciliation is requested after it. */
    private const CHANGE = 'a tax rule or rate changed';

    public function __construct(
        private readonly ReconciliationState $reconciliationState,
    ) {
    }

    public function afterSave(object $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }

    public function afterDelete(object $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }

    public function afterDeleteById(object $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }

    public function afterImportFromCsvFile(object $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }
}
