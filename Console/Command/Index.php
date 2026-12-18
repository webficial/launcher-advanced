<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Console\Command;

use Magento\Framework\Lock\LockManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Webficial\LauncherAdvanced\Model\Index\LookupIndex;

class Index extends Command
{
    /**
     * Initialize the lookup command.
     *
     * @param LookupIndex $index
     * @param LockManagerInterface $lock
     */
    public function __construct(private LookupIndex $index, private LockManagerInterface $lock)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('webficial:launcher:index')
            ->setDescription('Build or inspect enabled Launcher lookup indexes')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show index state only')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Restart selected enabled indexes from ID zero')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'email or track');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = $input->getOption('type');
        if ($type !== null && !isset(LookupIndex::SOURCES[$type])) {
            $output->writeln('<error>Unknown index type.</error>');
            return 1;
        }
        $types = $type === null ? array_keys(LookupIndex::SOURCES) : [$type];
        $enabled = array_values(array_intersect($types, $this->index->enabledTypes()));
        if ($input->getOption('status')) {
            foreach ($types as $name) {
                if (!in_array($name, $enabled, true)) {
                    $output->writeln($name . ': disabled');
                    continue;
                }
                $state = $this->index->state($name);
                $output->writeln($name . ': ' . ($state['ready'] ? 'ready' : 'building') .
                    ', cursor ' . $state['cursor_id']);
            }
            return 0;
        }
        foreach (array_diff($types, $enabled) as $name) {
            $output->writeln($name . ': disabled; skipped');
        }
        if (!$enabled) {
            $output->writeln('No selected custom index is enabled. Enable it in Admin configuration first.');
            return $type === null ? 0 : 1;
        }
        if (!$this->lock->lock('webficial_launcher_sync', 0)) {
            $output->writeln('Another Launcher synchronization is running.');
            return 1;
        }
        $status = 0;
        try {
            foreach ($enabled as $name) {
                try {
                    if ($input->getOption('rebuild')) {
                        $this->index->reset($name);
                    }
                    do {
                        $complete = $this->index->batch($name);
                    } while (!$complete);
                    $output->writeln($name . ': complete');
                } catch (\Throwable $exception) {
                    $output->writeln($name . ': failed: ' . get_class($exception));
                    $status = 1;
                }
            }
        } finally {
            $this->lock->unlock('webficial_launcher_sync');
        }
        return $status;
    }
}
