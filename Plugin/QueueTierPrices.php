<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Catalog\Api\TierPriceStorageInterface;

/**
 * Queues the products whose tier prices TierPriceStorageInterface wrote (update, replace,
 * delete), which raises no product event.
 */
class QueueTierPrices
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterUpdate(TierPriceStorageInterface $subject, $result, array $prices)
    {
        $this->queue->addProductsBySku(array_map(fn ($price) => $price->getSku(), $prices), 'tier_prices_update');

        return $result;
    }

    public function afterReplace(TierPriceStorageInterface $subject, $result, array $prices)
    {
        $this->queue->addProductsBySku(array_map(fn ($price) => $price->getSku(), $prices), 'tier_prices_replace');

        return $result;
    }

    public function afterDelete(TierPriceStorageInterface $subject, $result, array $prices)
    {
        $this->queue->addProductsBySku(array_map(fn ($price) => $price->getSku(), $prices), 'tier_prices_delete');

        return $result;
    }
}
