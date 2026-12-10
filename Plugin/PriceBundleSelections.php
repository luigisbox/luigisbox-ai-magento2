<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\GroupPrices;
use Magento\Bundle\Pricing\Price\BundleSelectionFactory;
use Magento\Catalog\Model\Product;

/**
 * Prices the selections of a dynamic bundle priced for a customer group (GroupPrices) with the
 * group's prices from the supported pricing extensions. Any other bundle is left alone.
 */
class PriceBundleSelections
{
    /**
     * @param GroupPrices $groupPrices a proxy, so a storefront request does not build it
     */
    public function __construct(private readonly GroupPrices $groupPrices)
    {
    }

    public function beforeCreate(
        BundleSelectionFactory $subject,
        Product $bundleProduct,
        Product $selection,
        $quantity,
        array $arguments = []
    ) {
        if ($bundleProduct->getData(GroupPrices::PRICING_SELECTIONS)) {
            $this->groupPrices->prepareSelection($bundleProduct, $selection);
        }

        return null;
    }
}
