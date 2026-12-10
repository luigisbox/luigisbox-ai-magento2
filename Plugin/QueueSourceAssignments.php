<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\InventoryCatalogApi\Api\BulkSourceAssignInterface;

/**
 * Queues products assigned to MSI sources in bulk, which Magento writes to their source items
 * directly, without any product or source item event.
 */
class QueueSourceAssignments
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterExecute(BulkSourceAssignInterface $subject, $result, array $skus)
    {
        $this->queue->addProductsBySku($skus, 'bulk_source_assign');

        return $result;
    }
}
