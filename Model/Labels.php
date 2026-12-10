<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Customer\Model\Group;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Product labels a guest sees in a store view, from third-party label extensions, which keep
 * them in their own tables. Supported: WeltPixel Product Labels.
 *
 * A label is sent by its name. Labels that start or end on a date reach the catalog with the
 * next reconciliation. WeltPixel keeps those dates in UTC (its admin form converts them from the
 * shop's time zone) and compares them with the UTC time now, and so does this.
 */
class Labels
{
    private const WELTPIXEL = 'WeltPixel_ProductLabels';
    private const WELTPIXEL_ENABLED_PATHS = [
        'weltpixel_productlabels/general/enable_category_page',
        'weltpixel_productlabels/general/enable_product_page',
    ];
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ModuleManager $moduleManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DateTime $dateTime,
    ) {
    }

    /**
     * @param int[] $productIds
     * @return array<int, string[]> product ID => label names, in the extension's display order
     */
    public function forProducts(StoreInterface $store, array $productIds): array
    {
        if ($productIds === [] || !$this->weltPixelShowsLabels($store)) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $storeId = (int)$store->getId();
        $now = $this->dateTime->gmtDate();
        $select = $connection->select()
            ->from(['label' => $this->resource->getTableName('weltpixel_productlabels')], ['title'])
            ->join(
                ['product' => $this->resource->getTableName('weltpixel_productlabels_rule_idx')],
                'product.rule_id = label.id',
                ['product_id']
            )
            ->where('label.status = 1')
            ->where('product.store_id = ?', $storeId)
            ->where('product.product_id IN (?)', $productIds)
            ->where('FIND_IN_SET(?, label.store_id) OR FIND_IN_SET(0, label.store_id)', $storeId)
            ->where('FIND_IN_SET(?, label.customer_group)', Group::NOT_LOGGED_IN_ID)
            ->where('label.valid_from IS NULL OR label.valid_from <= ?', $now)
            ->where('label.valid_to IS NULL OR label.valid_to >= ?', $now)
            ->order(['label.priority', 'label.id']);

        $labels = [];
        foreach ($connection->fetchAll($select) as $row) {
            $title = trim((string)$row['title']);
            if ($title !== '') {
                $labels[(int)$row['product_id']][] = $title;
            }
        }

        return array_map(fn (array $titles) => array_values(array_unique($titles)), $labels);
    }

    private function weltPixelShowsLabels(StoreInterface $store): bool
    {
        if (!$this->moduleManager->isEnabled(self::WELTPIXEL)) {
            return false;
        }
        foreach (self::WELTPIXEL_ENABLED_PATHS as $path) {
            if ($this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $store->getId())) {
                return true;
            }
        }

        return false;
    }
}
