<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Backend;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\SentObjects;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * The product identity (Config::identityMode()), which every product's and category's `@id` is made
 * from. Once anything was sent to any catalog, synced by a store view now or not, a save does not
 * change it: every `@id` would change, and Luigi's Box would hold each object twice until a
 * reconciliation, which refuses to delete that many.
 */
class Identity extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Config $settings,
        private readonly SentObjects $sentObjects,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        if ((string)$this->getValue() !== $this->settings->identityMode() && $this->sentObjects->hasAny()) {
            throw new LocalizedException(__(
                'The product identity cannot be changed once a catalog has synced: every product and category '
                . 'would become new to Luigi\'s Box, and the old ones would stay until a reconciliation. If you need '
                . 'to change it, contact Luigi\'s Box support.'
            ));
        }

        return parent::beforeSave();
    }
}
