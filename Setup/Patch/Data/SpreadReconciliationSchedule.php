<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Setup\Patch\Data;

use LuigisboxAi\Integration\Model\Config\ReconciliationCron;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Stores the reconciliation's cron expression for the schedule in effect at installation, moved off
 * minute 0 for this shop.
 */
class SpreadReconciliationSchedule implements DataPatchInterface
{
    public function __construct(
        private readonly ReconciliationCron $reconciliationCron,
        private readonly ScopeConfigInterface $scopeConfig,
    ) {
    }

    public function apply(): self
    {
        $this->reconciliationCron->save((string)$this->scopeConfig->getValue(ReconciliationCron::SCHEDULE_PATH));

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
