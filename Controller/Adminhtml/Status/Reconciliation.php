<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Controller\Adminhtml\Status;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * Requests a reconciliation, to run as soon as none is running, opening reconciliations also where
 * the last one is blocked.
 */
class Reconciliation extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'LuigisboxAi_Integration::reconcile';

    public function __construct(
        Action\Context $context,
        private readonly ReconciliationState $state,
        private readonly Config $config,
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        if (!$this->config->isConnected()) {
            $this->messageManager->addErrorMessage(__('Connect the shop to Luigi\'s Box AI in the settings first.'));

            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        $this->state->requestReplacingAll();
        $this->messageManager->addSuccessMessage(
            __('A reconciliation was requested; the page shows when it starts.')
        );

        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
