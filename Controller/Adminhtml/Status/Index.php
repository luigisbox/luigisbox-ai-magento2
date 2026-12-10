<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Controller\Adminhtml\Status;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'LuigisboxAi_Integration::status';

    public function __construct(Action\Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu('LuigisboxAi_Integration::status');
        $page->getConfig()->getTitle()->prepend(__("Luigi's Box AI synchronization"));

        return $page;
    }
}
