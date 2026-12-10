<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Source;

use LuigisboxAi\Integration\Model\Config;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * How products are identified in Luigi's Box.
 */
class Identity implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::IDENTITY_ID, 'label' => __('Magento ID')],
            ['value' => Config::IDENTITY_URL, 'label' => __('URL')],
            ['value' => Config::IDENTITY_SKU, 'label' => __('SKU')],
        ];
    }
}
