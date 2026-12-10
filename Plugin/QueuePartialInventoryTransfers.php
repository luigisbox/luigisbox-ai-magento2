<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\InventoryCatalogApi\Api\BulkPartialInventoryTransferInterface;
use Magento\InventoryCatalogApi\Api\Data\PartialInventoryTransferItemInterface;

/**
 * Queues products part of whose MSI quantities were moved from one source to another, which
 * Magento writes to their source items directly, without any product or source item event.
 */
class QueuePartialInventoryTransfers
{
    public function __construct(private readonly Queue $queue)
    {
    }

    /**
     * @param PartialInventoryTransferItemInterface[] $items
     */
    public function afterExecute(
        BulkPartialInventoryTransferInterface $subject,
        $result,
        string $originSourceCode,
        string $destinationSourceCode,
        array $items
    ) {
        $this->queue->addProductsBySku(
            array_map(fn (PartialInventoryTransferItemInterface $item) => $item->getSku(), $items),
            'bulk_partial_inventory_transfer'
        );

        return $result;
    }
}
