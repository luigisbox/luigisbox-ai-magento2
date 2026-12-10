<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\AdvancedPricingImportExport\Model\Import\AdvancedPricing;

/**
 * Asks for a reconciliation after an Advanced Pricing import, which writes tier prices without any
 * product event and keeps the SKUs it wrote to itself.
 *
 * Never throws into the import: a missed request is caught by the next scheduled reconciliation.
 */
class RequestReconciliationForAdvancedPricingImport
{
    /** What changed, as a reconciliation is requested after it. */
    private const CHANGE = 'an Advanced Pricing import';

    public function __construct(
        private readonly ReconciliationState $reconciliationState,
    ) {
    }

    public function afterSaveAdvancedPricing(AdvancedPricing $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }

    public function afterReplaceAdvancedPricing(AdvancedPricing $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }

    public function afterDeleteAdvancedPricing(AdvancedPricing $subject, $result)
    {
        $this->reconciliationState->requestSafely(self::CHANGE);

        return $result;
    }
}
