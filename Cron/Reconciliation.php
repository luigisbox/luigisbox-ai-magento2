<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Cron;

use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\ReconciliationRunner;
use LuigisboxAi\Integration\Model\ReconciliationState;
use LuigisboxAi\Integration\Model\RunLog;
use Magento\Framework\Lock\LockManagerInterface;

class Reconciliation
{
    private const LOCK = 'luigisbox_ai_reconciliation';
    /** Held while a reconciliation runs, and not while closes are only followed. */
    public const RUN_LOCK = 'luigisbox_ai_reconciliation_run';
    /** Minutes after a reconciliation ran to the end in which a scheduled one would repeat it. */
    private const RECENT_MINUTES = 10;

    public function __construct(
        private readonly ReconciliationRunner $runner,
        private readonly LockManagerInterface $lockManager,
        private readonly RunLog $runLog,
        private readonly Config $config,
        private readonly ReconciliationState $state,
    ) {
    }

    /**
     * The scheduled reconciliation, unless one ran to the end in the last few minutes or one is
     * running. While closes are only being followed, it is requested to run once that is done.
     */
    public function execute(): void
    {
        $finished = $this->state->lastFinishedAt();
        if ($finished !== null && strtotime($finished . ' UTC') > time() - self::RECENT_MINUTES * 60) {
            return;
        }
        // A reconciliation can outlast the shortest schedule on a big shop; never run two at once.
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            if ($this->lockManager->isLocked(self::RUN_LOCK)) {
                $this->runLog->add(RunLog::KIND_RECONCILIATION, '', [
                    'status' => 'warning',
                    'message' => 'Skipped: the previous reconciliation is still running',
                ]);
            } else {
                $this->state->requestNow();
            }
            return;
        }
        try {
            $this->run();
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * Every minute, unless a reconciliation is running: follows the reconciliations whose close
     * still runs, then runs a reconciliation if one is due.
     */
    public function executeIfDue(): void
    {
        if (!$this->config->isConnected() || !$this->lockManager->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $this->runner->follow();
            if ($this->state->isDue()) {
                $this->run();
            }
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    private function run(): void
    {
        $this->lockManager->lock(self::RUN_LOCK, 0);
        try {
            $this->runner->run();
        } finally {
            $this->lockManager->unlock(self::RUN_LOCK);
        }
    }
}
