<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\StockRows;
use Magento\InventorySales\Model\GetProductAvailableQty;

/**
 * Answers MSI's per-SKU sum of a product's in-stock items in the enabled sources of a stock from
 * the source items read at once (StockRows); a SKU not among them is summed by MSI.
 */
class ServeReadStockSourceQuantities
{
    public function __construct(private readonly StockRows $stockRows)
    {
    }

    public function aroundExecute(
        GetProductAvailableQty $subject,
        callable $proceed,
        string $sku,
        int $stockId
    ): float {
        return $this->stockRows->has($sku, $stockId)
            ? $this->stockRows->sourceQuantity($sku)
            : $proceed($sku, $stockId);
    }
}
