<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\StockRows;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;

/**
 * Answers MSI's per-SKU read of a stock's row (its stock index, or the legacy stock status for the
 * default stock) from the rows read at once (StockRows); a SKU not among them is read by MSI.
 */
class ServeReadStockItems
{
    public function __construct(private readonly StockRows $stockRows)
    {
    }

    public function aroundExecute(
        GetStockItemDataInterface $subject,
        callable $proceed,
        string $sku,
        int $stockId
    ): ?array {
        return $this->stockRows->hasStockItem($sku, $stockId)
            ? $this->stockRows->stockItem($sku)
            : $proceed($sku, $stockId);
    }
}
