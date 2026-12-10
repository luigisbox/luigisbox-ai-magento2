<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Queues the product of a product event: save, delete, or a stock item save.
 *
 * A deleted product's parents and parts are read before the delete, while its links still exist,
 * and queued with it after the delete is committed. Magento keeps one observer instance per
 * request, so they survive.
 */
class ProductChanged implements ObserverInterface
{
    private const DELETE_BEFORE = 'catalog_product_delete_before';
    private const DELETE_COMMITTED = 'catalog_product_delete_commit_after';

    /** @var array<int, int[]> product ID => IDs of its parents and parts, read before a delete */
    private array $deletedRelations = [];

    public function __construct(private readonly Queue $queue)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $productId = (int)($event->getProduct()?->getId() ?? $event->getItem()?->getProductId());
        if (!$productId) {
            return;
        }
        $reason = (string)$event->getName();
        if ($reason === self::DELETE_BEFORE) {
            $this->deletedRelations[$productId] = $this->queue->relatedProductIds([$productId]);

            return;
        }
        $relatedIds = null;
        if ($reason === self::DELETE_COMMITTED) {
            $relatedIds = $this->deletedRelations[$productId] ?? null;
            unset($this->deletedRelations[$productId]);
        }
        $this->queue->addProducts([$productId], $reason, $relatedIds);
    }
}
