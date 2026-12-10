<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Queues the products of a bulk or sales event: an imported batch, every product of an import once
 * it has written all it writes, placed orders, a cancelled order item, or a credit memo. None of
 * them raises a product save.
 *
 * An import writes a batch's product rows before its links, variants, options and stock, all of
 * which follow every batch; its products are queued again once it has written them, so a product
 * sent half-written meanwhile is sent again.
 */
class ProductsChanged implements ObserverInterface
{
    /** The event an import dispatches once it has written everything. */
    private const IMPORT_FINISHED = 'catalog_product_import_finish_before';

    public function __construct(private readonly Queue $queue)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $reason = $event->getName();
        if ($event->getProductIds()) {
            $this->queue->addProducts((array)$event->getProductIds(), $reason);
        }
        $adapter = $event->getData('adapter');
        if ($reason === self::IMPORT_FINISHED && is_object($adapter) && is_callable([$adapter, 'getNewSku'])) {
            // The products the import wrote, by SKU; rows it skipped have no ID.
            $productIds = array_values(array_filter(array_column((array)$adapter->getNewSku(), 'entity_id')));
            if ($productIds) {
                $this->queue->addProducts($productIds, $reason);
            }
        }
        if ($event->getBunch()) {
            $this->queue->addProductsBySku(array_column((array)$event->getBunch(), 'sku'), $reason);
        }
        $items = $event->getItem() ? [$event->getItem()] : [];
        foreach ([$event->getOrder(), ...(array)$event->getOrders(), $event->getCreditmemo()] as $sale) {
            // An event's orders may hold anything; only a sale has items.
            if (is_object($sale) && is_callable([$sale, 'getAllItems'])) {
                $items = [...$items, ...$sale->getAllItems()];
            }
        }
        if ($items) {
            // With stock bands, a product is sent only if its band changed.
            $this->queue->addProducts(array_map(fn ($item) => $item->getProductId(), $items), $reason);
        }
    }
}
