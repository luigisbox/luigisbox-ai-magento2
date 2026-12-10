<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

/**
 * What MSI reads per SKU for a product's availability in a stock, read at once for a set of SKUs
 * and kept until forgotten: their stock rows, stock assignments, reservations and in-stock source
 * items. A SKU read without a row has none, unless only the rows found were kept.
 */
class StockRows
{
    private ?int $stockId = null;

    /** @var array<string, true> SKUs read */
    private array $skus = [];

    /** @var array<string, array{quantity: string, is_salable: string}> SKU => its stock row */
    private array $stockItems = [];

    /** Whether a SKU read without a stock row has none; otherwise MSI looks for it elsewhere. */
    private bool $everyStockItem = false;

    /** @var array<string, true>|null SKUs with a source in the stock; null when not read */
    private ?array $assignedSkus = null;

    /** @var array<string, float> SKU => sum of its reservations */
    private array $reservations = [];

    /** @var array<string, float> SKU => quantity of its in-stock items in the stock's enabled sources */
    private array $sourceQuantities = [];

    /**
     * @param string[] $skus
     * @param array<string, array{quantity: string, is_salable: string}> $stockItems SKU => row
     * @param bool $everyStockItem whether a SKU without a row in $stockItems has none
     * @param string[]|null $assignedSkus SKUs with a source in the stock; null when not read
     * @param array<string, float> $reservations SKU => sum of its reservations, of those with any
     * @param array<string, float> $sourceQuantities SKU => quantity of its in-stock source items, of
     *     those with any
     */
    public function keep(
        int $stockId,
        array $skus,
        array $stockItems,
        bool $everyStockItem,
        ?array $assignedSkus,
        array $reservations,
        array $sourceQuantities
    ): void {
        $this->stockId = $stockId;
        $this->skus = array_fill_keys($skus, true);
        $this->stockItems = $stockItems;
        $this->everyStockItem = $everyStockItem;
        $this->assignedSkus = $assignedSkus === null ? null : array_fill_keys($assignedSkus, true);
        $this->reservations = $reservations;
        $this->sourceQuantities = $sourceQuantities;
    }

    public function forget(): void
    {
        $this->stockId = null;
        $this->skus = [];
        $this->stockItems = [];
        $this->everyStockItem = false;
        $this->assignedSkus = null;
        $this->reservations = [];
        $this->sourceQuantities = [];
    }

    public function has(string $sku, int $stockId): bool
    {
        return $stockId === $this->stockId && isset($this->skus[$sku]);
    }

    public function hasStockItem(string $sku, int $stockId): bool
    {
        return $this->has($sku, $stockId) && ($this->everyStockItem || isset($this->stockItems[$sku]));
    }

    /**
     * The SKU's stock row, as MSI's GetStockItemData reads it; null when it has none.
     *
     * @return array{quantity: string, is_salable: string}|null
     */
    public function stockItem(string $sku): ?array
    {
        return $this->stockItems[$sku] ?? null;
    }

    public function hasAssignment(string $sku, int $stockId): bool
    {
        return $this->assignedSkus !== null && $this->has($sku, $stockId);
    }

    public function isAssigned(string $sku): bool
    {
        return isset($this->assignedSkus[$sku]);
    }

    /** The sum of the SKU's reservations, as MSI's GetReservationsQuantity reads it. */
    public function reservations(string $sku): float
    {
        return $this->reservations[$sku] ?? 0.0;
    }

    /** Whether the SKU has an in-stock item in an enabled source of the stock. */
    public function isAnySourceItemInStock(string $sku): bool
    {
        return isset($this->sourceQuantities[$sku]);
    }

    /** The quantity of the SKU's in-stock items in the stock's enabled sources, as MSI sums it. */
    public function sourceQuantity(string $sku): float
    {
        return $this->sourceQuantities[$sku] ?? 0.0;
    }
}
