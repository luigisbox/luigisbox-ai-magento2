<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Plugin;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Catalog\Model\Product\Action;

/**
 * Queues the products Product\Action changed (attributes, status, websites), which raises no
 * product event, after the change is written: queued before, they could be sent with their old
 * data.
 */
class QueueProductActions
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function afterUpdateAttributes(Action $subject, $result, $productIds)
    {
        $this->queue->addProducts((array)$productIds, 'mass_attribute_update');

        return $result;
    }

    public function afterUpdateWebsites(Action $subject, $result, $productIds)
    {
        $this->queue->addProducts((array)$productIds, 'mass_website_update');

        return $result;
    }
}
