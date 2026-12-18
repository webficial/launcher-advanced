<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Console\Command;

use Magento\Framework\Indexer\IndexerRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Webficial\LauncherAdvanced\Api\SearchEngineInterface;
use Webficial\LauncherAdvanced\Model\OpenSearch\Settings;

class OpenSearchStatus extends Command
{
    /**
     * Initialize the catalog status command.
     *
     * @param Settings $settings
     * @param SearchEngineInterface $client
     * @param IndexerRegistry $indexers
     */
    public function __construct(
        private Settings $settings,
        private SearchEngineInterface $client,
        private IndexerRegistry $indexers,
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('webficial:launcher:opensearch:status')
            ->setDescription('Check selected Launcher Advanced OpenSearch indexes and their active document counts.');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = 0;
        foreach (array_keys(Settings::TYPES) as $type) {
            if (!$this->settings->enabled($type)) {
                $output->writeln($type . ': disabled or unsupported catalog schema');
                continue;
            }
            try {
                $scheduled = $this->indexers->get($this->settings->indexerId($type))->isScheduled();
                $alias = $this->settings->alias($type);
                $targets = $this->client->targets($alias);
                if (!$scheduled || !$targets) {
                    $output->writeln($type . ': not ready; set mode to schedule and reindex.');
                    $status = 1;
                    continue;
                }
                $count = $this->client->count($targets[0]);
                $output->writeln($type . ': active ' . $targets[0] . ' (' . $count . ' documents)');
            } catch (\Throwable $exception) {
                $output->writeln($type . ': unavailable (' . get_class($exception) . ')');
                $status = 1;
            }
        }
        return $status;
    }
}
