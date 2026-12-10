<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The reconciliation frequencies a merchant can choose, as cron expressions. Nothing more frequent
 * than hourly: a reconciliation builds every product of every store view.
 */
class ReconciliationSchedule implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => '0 * * * *', 'label' => __('Every hour')],
            ['value' => '0 */3 * * *', 'label' => __('Every 3 hours')],
            ['value' => '0 */6 * * *', 'label' => __('Every 6 hours')],
            ['value' => '0 */12 * * *', 'label' => __('Every 12 hours')],
            ['value' => '0 2 * * *', 'label' => __('Once a day')],
        ];
    }
}
