<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Observer;

use LuigisboxAi\Integration\Model\Queue;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Queues a saved or deleted blog post of a supported blog extension (Magefan or Mageplaza).
 *
 * On a shop with both blogs, a Mageplaza post queues the Magefan post with the same ID, which is
 * only built again: Magefan's posts are the ones sent.
 */
class ArticleChanged implements ObserverInterface
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function execute(Observer $observer): void
    {
        $post = $observer->getEvent()->getDataObject();
        if ($post?->getId()) {
            $this->queue->addArticles([(int)$post->getId()], $observer->getEvent()->getName());
        }
    }
}
