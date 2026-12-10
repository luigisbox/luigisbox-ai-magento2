<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\InventoryCatalogApi\Api\BulkSourceUnassignInterface;

/**
 * Queues products unassigned from MSI sources in bulk, which Magento deletes from their source
 * items directly, without any product or source item event.
 */
class QueueSourceUnassignments
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterExecute(BulkSourceUnassignInterface $subject, $result, array $skus)
    {
        $this->queue->addProductsBySku($skus, 'bulk_source_unassign');

        return $result;
    }
}
