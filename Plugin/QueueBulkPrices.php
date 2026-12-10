<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Catalog\Api\BasePriceStorageInterface;

/**
 * Queues the products whose base prices BasePriceStorageInterface::update() wrote, which raises
 * no product event.
 */
class QueueBulkPrices
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterUpdate(BasePriceStorageInterface $subject, $result, array $prices)
    {
        $this->queue->addProductsBySku(array_map(fn ($price) => $price->getSku(), $prices), 'base_prices_update');

        return $result;
    }
}
