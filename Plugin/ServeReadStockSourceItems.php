<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\StockRows;
use Magento\InventorySales\Model\ResourceModel\GetIsAnySourceItemInStock;

/**
 * Answers MSI's per-SKU check whether a product has an in-stock item in an enabled source of a
 * stock from the source items read at once (StockRows); a SKU not among them is checked by MSI.
 */
class ServeReadStockSourceItems
{
    public function __construct(private readonly StockRows $stockRows)
    {
    }

    public function aroundExecute(
        GetIsAnySourceItemInStock $subject,
        callable $proceed,
        string $sku,
        int $stockId
    ): bool {
        return $this->stockRows->has($sku, $stockId)
            ? $this->stockRows->isAnySourceItemInStock($sku)
            : $proceed($sku, $stockId);
    }
}
