<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Cron;

use Psr\Log\LoggerInterface;
use Webficial\LauncherAdvanced\Model\OpenSearch\IndexManager;
use Webficial\LauncherAdvanced\Model\OpenSearch\Settings;

/** Reconcile time-based Commerce content changes without touching storefront indexes. */
class CatalogSync
{
    public function __construct(
        private Settings $settings,
        private IndexManager $manager,
        private LoggerInterface $logger,
    ) {
    }

    public function execute(): void
    {
        if (!$this->settings->versioned()) {
            return;
        }
        foreach (array_keys(Settings::TYPES) as $type) {
            try {
                $this->manager->reconcileVersioned($type);
            } catch (\Throwable $error) {
                $this->logger->warning(
                    'Launcher Commerce catalog reconciliation unavailable: ' . $type,
                    ['exception_type' => get_class($error)],
                );
            }
        }
    }
}
