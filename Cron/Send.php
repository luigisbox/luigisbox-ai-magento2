<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Cron;

use LuigisboxAi\Integration\Model\Sync;
use Magento\Framework\Lock\LockManagerInterface;

class Send
{
    /** Held while the job runs. */
    public const LOCK = 'luigisbox_ai_send';

    public function __construct(
        private readonly Sync $sync,
        private readonly LockManagerInterface $lockManager,
    ) {
    }

    public function execute(): void
    {
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $this->sync->sendChanges();
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }
}
