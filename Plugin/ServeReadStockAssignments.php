<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\StockRows;
use Magento\InventoryApi\Model\IsProductAssignedToStockInterface;

/**
 * Answers MSI's per-SKU check whether a product has a source in a stock from the assignments read
 * at once (StockRows); a SKU not among them is checked by MSI.
 */
class ServeReadStockAssignments
{
    public function __construct(private readonly StockRows $stockRows)
    {
    }

    public function aroundExecute(
        IsProductAssignedToStockInterface $subject,
        callable $proceed,
        string $sku,
        int $stockId
    ): bool {
        return $this->stockRows->hasAssignment($sku, $stockId)
            ? $this->stockRows->isAssigned($sku)
            : $proceed($sku, $stockId);
    }
}
