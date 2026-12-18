<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Cron;

use Magento\Framework\Lock\LockManagerInterface;
use Webficial\LauncherAdvanced\Model\Index\LookupIndex;
use Psr\Log\LoggerInterface;

class Sync
{
    /**
     * Initialize scheduled sales lookup reconciliation.
     *
     * @param LookupIndex $index
     * @param LockManagerInterface $lock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private LookupIndex $index,
        private LockManagerInterface $lock,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Process up to five batches per enabled sales provider without waiting for other writers.
     */
    public function execute(): void
    {
        $enabled = $this->index->enabledTypes();
        if (!$enabled || !$this->lock->lock('webficial_launcher_sync', 0)) {
            return;
        }
        try {
            foreach ($enabled as $type) {
                try {
                    for ($i = 0; $i < 5; $i++) {
                        if ($this->index->batch($type)) {
                            break;
                        }
                    }
                } catch (\Throwable $exception) {
                    $this->logger->error(
                        'Launcher index synchronization failed: ' . $type,
                        ['exception_type' => get_class($exception)]
                    );
                }
            }
        } finally {
            $this->lock->unlock('webficial_launcher_sync');
        }
    }
}
