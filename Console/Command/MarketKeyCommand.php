<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Console\Command;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\Config\Backend\MarketKey;
use LuigisboxAi\Integration\Model\ReconciliationState;
use Magento\Config\Console\Command\EmulatedAdminhtmlAreaProcessor;
use Magento\Config\Model\PreparedValueFactory;
use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Changes a store view's market key, also once its catalog has synced, which the settings refuse.
 * The key is checked by the same rules as in the settings; the whole catalog is then sent again
 * under the new field names, with a reconciliation that replaces blocked ones in the catalog.
 */
class MarketKeyCommand extends Command
{
    private const STORE_VIEW = 'store-view-code';
    private const KEY = 'new-key';
    private const YES = 'yes';

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $settings,
        private readonly PreparedValueFactory $preparedValueFactory,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly EmulatedAdminhtmlAreaProcessor $adminhtmlArea,
        private readonly ReconciliationState $reconciliationState,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('luigisbox-ai:market-key')
            ->setDescription('Changes a store view\'s market key, and sends its whole catalog again under it')
            ->addArgument(self::STORE_VIEW, InputArgument::REQUIRED, 'Code of the store view')
            ->addArgument(self::KEY, InputArgument::REQUIRED, 'Its new market key')
            ->addOption(self::YES, 'y', InputOption::VALUE_NONE, 'Change it without asking');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // The setting's backend model, which checks the key, is known only in the adminhtml area.
        return $this->adminhtmlArea->process(fn (): int => $this->change($input, $output));
    }

    private function change(InputInterface $input, OutputInterface $output): int
    {
        $code = (string)$input->getArgument(self::STORE_VIEW);
        try {
            $storeId = (int)$this->storeManager->getStore($code)->getId();
        } catch (NoSuchEntityException) {
            $output->writeln(sprintf('<error>There is no store view %s.</error>', $code));

            return Cli::RETURN_FAILURE;
        }
        $catalogId = $this->settings->catalogId($storeId);
        if ($catalogId === '') {
            $output->writeln(sprintf(
                '<error>Store view %s has no catalog ID; set it in the settings with the market key.</error>',
                $code
            ));

            return Cli::RETURN_FAILURE;
        }
        $oldKey = $this->settings->marketKey($storeId);
        /** @var MarketKey $value */
        $value = $this->preparedValueFactory->create(
            Config::MARKET_KEY_PATH,
            (string)$input->getArgument(self::KEY),
            ScopeInterface::SCOPE_STORES,
            $code
        );
        try {
            $value->validate();
        } catch (LocalizedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Cli::RETURN_FAILURE;
        }
        $newKey = (string)$value->getValue();
        if ($newKey === $oldKey) {
            $output->writeln(sprintf('Store view %s already has the market key "%s".', $code, $newKey));

            return Cli::RETURN_SUCCESS;
        }

        $output->writeln([
            sprintf('Store view %s, catalog %s: market key "%s" -> "%s".', $code, $catalogId, $oldKey, $newKey),
            sprintf(
                'The whole catalog is sent again, with this store view\'s fields named price_%s and the like.',
                $newKey
            ),
            $oldKey === ''
                ? 'The store view\'s channel in Luigi\'s Box reads them once it is set up for this key.'
                : sprintf(
                    'The store view\'s channel in Luigi\'s Box keeps reading price_%s and the like until Luigi\'s '
                    . 'Box support updates it.',
                    $oldKey
                ),
        ]);
        if (!$input->getOption(self::YES)) {
            /** @var QuestionHelper $questions */
            $questions = $this->getHelper('question');
            if (!$questions->ask($input, $output, new ConfirmationQuestion('Change it? [y/N] ', false))) {
                $output->writeln('Nothing changed.');

                return Cli::RETURN_FAILURE;
            }
        }

        $this->configWriter->save(Config::MARKET_KEY_PATH, $newKey, ScopeInterface::SCOPE_STORES, $storeId);
        $this->cacheTypeList->cleanType(ConfigCache::TYPE_IDENTIFIER);
        // One that fails is recorded, as the key is already saved.
        $this->reconciliationState->safely(
            fn () => $value->requestResend($catalogId, $oldKey),
            'the market key of store view ' . $code . ' changed'
        );
        $output->writeln(sprintf(
            'Market key of store view %s set to "%s"; a reconciliation sends catalog %s again as soon as possible.',
            $code,
            $newKey,
            $catalogId
        ));

        return Cli::RETURN_SUCCESS;
    }
}
