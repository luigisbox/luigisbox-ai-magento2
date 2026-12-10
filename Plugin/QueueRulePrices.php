<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\CatalogRule\Model\Indexer\IndexBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Queues products after Magento has rebuilt their catalog price rule prices, whether on save or
 * by schedule, so they are sent with the rule prices the storefront shows. A full rebuild queues
 * only the products whose rule prices for today, in any website or customer group, differ from
 * their rule prices before it for today or for yesterday: those it changed, and those whose rule
 * price changed at midnight, which the storefront shows without a rebuild. Rule prices that
 * cannot be read never fail the rebuild: a reconciliation is asked for instead, which sends what
 * changed.
 */
class QueueRulePrices
{
    private const TABLE = 'catalogrule_product_price';

    /**
     * @var array<int, array<int, int>> checksums of the products' rule prices for today and for
     *     yesterday (rulePrices()), before the full rebuild
     */
    private ?array $before = null;
    private ?\Throwable $beforeFailure = null;

    public function __construct(
        private readonly Queue $queue,
        private readonly ReconciliationState $reconciliationState,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function afterReindexById(IndexBuilder $subject, $result, $id)
    {
        $this->queue([(int)$id]);

        return $result;
    }

    public function afterReindexByIds(IndexBuilder $subject, $result, array $ids)
    {
        $this->queue($ids);

        return $result;
    }

    public function beforeReindexFull(IndexBuilder $subject): void
    {
        $this->beforeFailure = null;
        try {
            $this->before = [$this->rulePrices(0), $this->rulePrices(-1)];
        } catch (\Throwable $e) {
            $this->before = null;
            $this->beforeFailure = $e;
        }
    }

    public function afterReindexFull(IndexBuilder $subject, $result)
    {
        $before = $this->before;
        $this->before = null;
        try {
            if ($before === null) {
                throw $this->beforeFailure ?? new \RuntimeException('the rule prices before it were not read');
            }
            $after = $this->rulePrices(0);
        } catch (\Throwable $e) {
            $this->logger->error(
                "Luigi's Box AI: the catalog price rules' prices could not be compared around a rebuild: "
                    . $e->getMessage(),
                ['exception' => $e]
            );
            $this->reconciliationState->requestSafely('catalog price rules were rebuilt');

            return $result;
        }
        $changed = [];
        foreach ($before as $checksums) {
            $changed += array_diff_assoc($checksums, $after) + array_diff_assoc($after, $checksums);
        }
        $productIds = array_keys($changed);
        sort($productIds);
        $this->queue($productIds);

        return $result;
    }

    /**
     * @param int[] $productIds
     */
    private function queue(array $productIds): void
    {
        if ($productIds !== []) {
            $this->queue->addProducts($productIds, 'catalogrule_index');
        }
    }

    /**
     * A checksum of each product's rule prices for a day in every website and customer group, of
     * the products that have one: the day the given number of days from today (-1 for yesterday).
     * The day is each website's own, as Magento dates the rule prices it writes for the website.
     *
     * @return array<int, int> product ID => checksum
     */
    private function rulePrices(int $days): array
    {
        $connection = $this->resource->getConnection();
        $conditions = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $storeId = (int)$this->storeManager->getGroup($website->getDefaultGroupId())->getDefaultStoreId();
            $conditions[] = '(' . $connection->quoteInto('website_id = ?', (int)$website->getId())
                . $connection->quoteInto(
                    ' AND rule_date = ?',
                    $this->timezone->scopeDate($storeId)->modify("$days days")->format('Y-m-d')
                )
                . ')';
        }
        if ($conditions === []) {
            return [];
        }
        // A row's hash is 60 bits of its MD5: a hash linear in XOR, as CRC32 is, would let the same
        // change of many rows cancel itself out of the BIT_XOR.
        $row = "CAST(CONV(LEFT(MD5(CONCAT_WS(',', website_id, customer_group_id, rule_price)), 15), 16, 10)"
            . " AS UNSIGNED)";
        $select = $connection->select()
            ->from(
                $this->resource->getTableName(self::TABLE),
                [
                    'product_id',
                    'checksum' => new \Zend_Db_Expr(
                        "CAST(CONV(LEFT(MD5(CONCAT_WS(':', COUNT(*), BIT_XOR($row))), 15), 16, 10) AS UNSIGNED)"
                    ),
                ]
            )
            ->where(implode(' OR ', $conditions))
            ->group('product_id');

        return array_map('intval', $connection->fetchPairs($select));
    }
}
