<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;

/**
 * Queues the products whose MSI source items SourceItemsSaveInterface saved, which raises no
 * product event.
 */
class QueueBulkStock
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterExecute(SourceItemsSaveInterface $subject, $result, array $sourceItems)
    {
        $this->queue->addProductsBySku(array_map(fn ($item) => $item->getSku(), $sourceItems), 'source_items_save');

        return $result;
    }
}
