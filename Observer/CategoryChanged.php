<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\Queue;
use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use Psr\Log\LoggerInterface;

/**
 * Queues a saved, moved or deleted category with every category below it (whether a category
 * belongs in search depends on the whole branch above it), and the products assigned to or
 * removed from it on the category page.
 *
 * A product lists the categories the catalog holds, by URL with the URL or SKU identity, so a
 * change to which of them the catalog holds or to their URLs also changes the products assigned
 * anywhere in the branch: a category deleted, moved, switched on or off, or given another URL key
 * with those identities. Those products are queued too, up to PRODUCTS_TO_QUEUE; a larger branch,
 * or one whose products cannot be read, gets a reconciliation instead, which compares the whole
 * shop and sends only what differs. Other changes, such as a name, are not resent on products:
 * products refer to categories by `@id`, which a name does not change, so no product is resent
 * (https://docs.luigisbox.ai/indexing/content-api/#changing-the-tree).
 *
 * A deleted branch and its products are read before the delete, while they still exist, and queued
 * after the delete is committed. Magento keeps one observer instance per request, so they survive.
 * Never throws into the change.
 */
class CategoryChanged implements ObserverInterface
{
    /**
     * Most products of a branch queued: a larger branch is a large share of the shop, which a
     * reconciliation compares in its own runs rather than filling the queue.
     */
    private const PRODUCTS_TO_QUEUE = 10_000;
    private const DELETE_BEFORE = 'catalog_category_delete_before';
    private const DELETE_COMMITTED = 'catalog_category_delete_commit_after';
    private const MOVE = 'category_move';

    /** @var array<int, string[]> category ID => IDs of its branch, read before a delete */
    private array $deletedBranches = [];
    /** @var array<int, int[]|null> category ID => products of its branch read before a delete, null if not */
    private array $deletedProducts = [];

    public function __construct(
        private readonly Queue $queue,
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly ReconciliationState $reconciliationState,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $category = $observer->getEvent()->getCategory();
        if (!$category?->getId()) {
            return;
        }
        $reason = $observer->getEvent()->getName();
        $categoryId = (int)$category->getId();
        $branch = explode(',', (string)$category->getAllChildren());
        if ($reason === self::DELETE_BEFORE) {
            $this->deletedBranches[$categoryId] = $branch;
            $this->deletedProducts[$categoryId] = $this->branchProductIds($branch);
            return;
        }
        $branchProducts = [];
        if ($reason === self::DELETE_COMMITTED) {
            $branch = $this->deletedBranches[$categoryId] ?? [$categoryId];
            // Nothing read before the delete: its products cannot be read any more.
            $branchProducts = array_key_exists($categoryId, $this->deletedProducts)
                ? $this->deletedProducts[$categoryId]
                : null;
            unset($this->deletedBranches[$categoryId], $this->deletedProducts[$categoryId]);
        } elseif ($this->changesItsProducts($category, $reason)) {
            $branchProducts = $this->branchProductIds($branch);
        }
        $this->queue->addCategories($branch, $reason);
        $products = [...(array)($category->getAffectedProductIds() ?? []), ...($branchProducts ?? [])];
        if ($products !== []) {
            $this->queue->addProducts($products, $reason);
        }
        if ($branchProducts === null) {
            $this->reconciliationState->requestSafely('a category changed');
        }
    }

    /**
     * Whether the change of a saved or moved category changes the documents of the products in its
     * branch.
     */
    private function changesItsProducts(AbstractModel $category, string $reason): bool
    {
        if ($reason === self::MOVE) {
            return true;
        }

        return $this->hasChanged($category, 'is_active')
            || $this->config->identityMode() !== Config::IDENTITY_ID
                && ($this->hasChanged($category, 'url_key') || $this->hasChanged($category, 'url_path'));
    }

    /**
     * Whether the save changed the attribute's value in effect in the category's store view. A store
     * view's value saved as "Use Default Value" is null, and the default then in effect may be the
     * value it had; one that cannot be read counts as changed.
     */
    private function hasChanged(AbstractModel $category, string $code): bool
    {
        if (!$category->dataHasChangedFor($code)) {
            return false;
        }
        if ($category->getData($code) !== null) {
            return true;
        }
        try {
            $inEffect = $category->getResource()
                ->getAttributeRawValue((int)$category->getId(), $code, (int)$category->getStoreId());
        } catch (\Throwable $e) {
            $this->logger->error("Luigi's Box AI: could not read the $code of a changed category: "
                . $e->getMessage(), ['exception' => $e]);

            return true;
        }

        return (string)$inEffect !== (string)$category->getOrigData($code);
    }

    /**
     * The products assigned to the categories; null when there are more than PRODUCTS_TO_QUEUE or
     * they cannot be read, which is logged.
     *
     * @param string[] $categoryIds
     * @return int[]|null
     */
    private function branchProductIds(array $categoryIds): ?array
    {
        try {
            $connection = $this->resource->getConnection();
            $productIds = array_map('intval', $connection->fetchCol(
                $connection->select()->distinct()
                    ->from($this->resource->getTableName('catalog_category_product'), 'product_id')
                    ->where('category_id IN (?)', array_map('intval', $categoryIds))
                    ->limit(self::PRODUCTS_TO_QUEUE + 1)
            ));
        } catch (\Throwable $e) {
            $this->logger->error("Luigi's Box AI: could not read the products of a changed category: "
                . $e->getMessage(), ['exception' => $e]);

            return null;
        }

        return count($productIds) > self::PRODUCTS_TO_QUEUE ? null : $productIds;
    }
}
