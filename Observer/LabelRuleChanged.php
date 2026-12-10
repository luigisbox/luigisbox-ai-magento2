<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\Queue;
use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Queues the products a WeltPixel product label applied to before it was saved or deleted, and
 * the ones it applies to after a save, so a narrowed or removed label also leaves the products
 * that dropped out of it.
 *
 * Runs on the label's save_before, delete_before and *_commit_after events. Magento keeps one
 * observer instance per request, so the products from before survive until after. Never throws
 * into the save or delete: when the products from before or after cannot be read, a
 * reconciliation is requested once the change is committed, outside its transaction.
 */
class LabelRuleChanged implements ObserverInterface
{
    /** @var array<int, int[]> label ID => product IDs it applied to before the change */
    private array $before = [];
    /** @var array<int, true> label IDs whose products from before could not be read */
    private array $unreadBefore = [];

    public function __construct(
        private readonly Queue $queue,
        private readonly ResourceConnection $resource,
        private readonly ReconciliationState $reconciliationState,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $label = $observer->getEvent()->getDataObject();
        if (!$label) {
            return;
        }
        $labelId = (int)$label->getId();
        $event = (string)$observer->getEvent()->getName();
        if (str_ends_with($event, '_before')) {
            // A new label applied to nothing before.
            if ($labelId) {
                $this->before[$labelId] = $this->indexedProductIds($labelId);
            }
            return;
        }
        $after = str_ends_with($event, '_save_commit_after') ? $this->matchingProductIds($label) : [];
        $this->queue->addProducts([...($this->before[$labelId] ?? []), ...($after ?? [])], $event);
        unset($this->before[$labelId]);
        if (isset($this->unreadBefore[$labelId]) || $after === null) {
            unset($this->unreadBefore[$labelId]);
            $this->reconciliationState->requestSafely('a product label changed');
        }
        // With WeltPixel's indexers on "Update by Schedule" the label index catches up only on the
        // next cron run, so these products may go out with their old labels; the reconciliation
        // then sends the difference, as with catalog price rules.
    }

    /**
     * The products the saved label applies to now; null when WeltPixel cannot tell.
     *
     * @return int[]|null
     */
    private function matchingProductIds(object $label): ?array
    {
        try {
            $productIds = [];
            // A list of [store ID => product ID] per matching product.
            foreach ($label->getMatchingProductIds() as $productIdsByStore) {
                array_push($productIds, ...array_values($productIdsByStore));
            }

            return $productIds;
        } catch (\Throwable $e) {
            $this->logger->error("Luigi's Box AI: could not read the products of product label "
                . (int)$label->getId() . ': ' . $e->getMessage(), ['exception' => $e]);

            return null;
        }
    }

    /**
     * The products the label's index lists; none when it cannot be read (a database error, or a
     * WeltPixel version without that table), and the label is marked so a reconciliation is asked
     * for instead.
     *
     * @return int[]
     */
    private function indexedProductIds(int $labelId): array
    {
        try {
            $connection = $this->resource->getConnection();

            return array_map('intval', $connection->fetchCol(
                $connection->select()->distinct()
                    ->from($this->resource->getTableName('weltpixel_productlabels_rule_idx'), 'product_id')
                    ->where('rule_id = ?', $labelId)
            ));
        } catch (\Throwable $e) {
            $this->logger->error("Luigi's Box AI: could not read the products of product label $labelId: "
                . $e->getMessage(), ['exception' => $e]);
            $this->unreadBefore[$labelId] = true;

            return [];
        }
    }
}
