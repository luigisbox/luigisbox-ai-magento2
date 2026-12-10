<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Backend;

use LuigisboxAi\Integration\Model\Config\ReconciliationCron;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * The reconciliation schedule setting; saving it stores the cron expression the reconciliation runs
 * on.
 */
class ReconciliationSchedule extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly ReconciliationCron $reconciliationCron,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function afterSave()
    {
        $this->reconciliationCron->save((string)$this->getValue());

        return parent::afterSave();
    }
}
