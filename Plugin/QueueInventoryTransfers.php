<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\InventoryCatalogApi\Api\BulkInventoryTransferInterface;

/**
 * Queues products whose MSI quantities were moved in bulk from one source to another, which
 * Magento writes to their source items directly, without any product or source item event.
 */
class QueueInventoryTransfers
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterExecute(BulkInventoryTransferInterface $subject, $result, array $skus)
    {
        $this->queue->addProductsBySku($skus, 'bulk_inventory_transfer');

        return $result;
    }
}
