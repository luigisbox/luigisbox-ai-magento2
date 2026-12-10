<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Catalog\Api\SpecialPriceStorageInterface;

/**
 * Queues products whose special prices were written in bulk through the REST API (typical for
 * ERP integrations), which Magento saves without any product event.
 */
class QueueSpecialPrices
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterUpdate(SpecialPriceStorageInterface $subject, $result, array $prices)
    {
        $this->queue->addProductsBySku(array_map(fn ($price) => $price->getSku(), $prices), 'special_prices_update');

        return $result;
    }

    public function afterDelete(SpecialPriceStorageInterface $subject, $result, array $prices)
    {
        $this->queue->addProductsBySku(array_map(fn ($price) => $price->getSku(), $prices), 'special_prices_delete');

        return $result;
    }
}
