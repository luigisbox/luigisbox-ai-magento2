<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * The cron expression the reconciliation runs on: the chosen schedule moved off minute 0 to a
 * minute fixed for this shop, so shops' reconciliations do not all start at the same time.
 */
class ReconciliationCron
{
    public const PATH = 'luigisbox_ai/sync/reconciliation_cron';
    public const SCHEDULE_PATH = 'luigisbox_ai/sync/reconciliation_schedule';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $writer,
    ) {
    }

    /** Stores the cron expression for the schedule. */
    public function save(string $schedule): void
    {
        $this->writer->save(self::PATH, $this->expression($schedule));
    }

    public function expression(string $schedule): string
    {
        $minute = crc32((string)$this->scopeConfig->getValue('web/unsecure/base_url')) % 60;

        return (string)preg_replace('/^0 /', $minute . ' ', $schedule);
    }
}
