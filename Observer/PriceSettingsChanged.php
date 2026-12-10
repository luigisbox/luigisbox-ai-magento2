<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Asks for a reconciliation when the admin saves settings that change every product's documents:
 * the stock options products use by default (Inventory > Stock Options and Product Stock Options:
 * manage stock, minimum sale quantity, out-of-stock threshold, backorders, display of out-of-stock
 * products), or any tax setting (tax classes, calculation, default destination, price display).
 * The reconciliation sends the products whose documents changed.
 *
 * Never throws into the save: a missed request is caught by the next scheduled reconciliation.
 */
class PriceSettingsChanged implements ObserverInterface
{
    /** The groups of settings, by their prefix, that change documents. */
    private const PATHS = ['cataloginventory/item_options/', 'cataloginventory/options/', 'tax/'];

    public function __construct(
        private readonly ReconciliationState $reconciliationState,
    ) {
    }

    public function execute(Observer $observer): void
    {
        foreach ((array)$observer->getEvent()->getData('changed_paths') as $path) {
            foreach (self::PATHS as $prefix) {
                if (str_starts_with((string)$path, $prefix)) {
                    $this->reconciliationState->requestSafely('stock or tax settings changed');

                    return;
                }
            }
        }
    }
}
