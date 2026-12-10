<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Backend;

use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * A setting whose change to a value that is not empty changes what is sent to Luigi's Box, so the
 * catalogs get a reconciliation as soon as possible once the save commits. A request that fails is
 * logged and recorded as a failed queuing run, as the save has already committed.
 */
class RequestsReconciliationOnChange extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly ReconciliationState $reconciliationState,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function afterSave()
    {
        if ($this->isValueChanged() && trim((string)$this->getValue()) !== '') {
            $this->requestOnCommit();
        }

        return parent::afterSave();
    }

    /** Requests a reconciliation as soon as possible once the save commits; one that fails is recorded. */
    protected function requestOnCommit(): void
    {
        // After the commit, so the request is not saved in a transaction that outlives its lock.
        $this->_getResource()->addCommitCallback(fn () => $this->reconciliationState->safely(
            fn () => $this->reconciliationState->requestNow(),
            'the setting ' . $this->getPath() . ' changed'
        ));
    }
}
