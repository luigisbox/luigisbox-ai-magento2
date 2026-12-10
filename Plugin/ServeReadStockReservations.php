<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\StockRows;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;

/**
 * Answers MSI's per-SKU sum of a product's reservations in a stock from the reservations read at
 * once (StockRows); a SKU not among them is summed by MSI.
 */
class ServeReadStockReservations
{
    public function __construct(private readonly StockRows $stockRows)
    {
    }

    public function aroundExecute(
        GetReservationsQuantityInterface $subject,
        callable $proceed,
        string $sku,
        int $stockId
    ): float {
        return $this->stockRows->has($sku, $stockId)
            ? $this->stockRows->reservations($sku)
            : $proceed($sku, $stockId);
    }
}
