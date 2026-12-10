<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\ObjectRelationProcessor;
use Magento\Framework\Model\ResourceModel\Db\TransactionManagerInterface;

/**
 * Queues products whose rows are deleted from the product entity table, with their parents and
 * parts read before the rows go: deleting a row deletes its links too.
 */
class QueueDeletedProductRows
{
    public function __construct(
        private readonly Queue $queue,
        private readonly ResourceConnection $resource,
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeDelete(
        ObjectRelationProcessor $subject,
        TransactionManagerInterface $transactionManager,
        AdapterInterface $connection,
        $table,
        $condition,
        array $involvedData
    ): void {
        if ($table !== $this->resource->getTableName('catalog_product_entity')) {
            return;
        }
        $productIds = (array)($involvedData['entity_id'] ?? []);
        // Inside the delete's transaction, the queuing waits for its commit and is dropped on a rollback.
        $this->queue->addProducts(
            $productIds,
            'product_rows_delete',
            $this->queue->relatedProductIds($productIds)
        );
    }
}
