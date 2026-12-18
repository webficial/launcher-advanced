<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Lock\LockManagerInterface;
use Webficial\LauncherAdvanced\Api\SearchEngineInterface;

/** Independent physical generations, publication only after a successful build. */
class IndexManager
{
    /**
     * Initialize catalog generation management.
     *
     * @param Settings $settings
     * @param Documents $documents
     * @param Mapping $mapping
     * @param SearchEngineInterface $client
     * @param ResourceConnection $resource
     * @param IndexerRegistry $indexers
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private Settings $settings,
        private Documents $documents,
        private Mapping $mapping,
        private SearchEngineInterface $client,
        private ResourceConnection $resource,
        private IndexerRegistry $indexers,
        private LockManagerInterface $locks,
    ) {
    }

    /**
     * Build a generation and replay concurrent changes before publication.
     *
     * @param string $type
     */
    public function full(string $type): void
    {
        // Unconfigured/disabled indexers must not break Magento's global reindex.
        if (!$this->settings->enabled($type) || !$this->settings->configured() ||
            !$this->indexers->get($this->settings->indexerId($type))->isScheduled()) {
            return;
        }
        $this->locked($type, function () use ($type): void {
            $indexerId = $this->settings->indexerId($type);
            if (!$this->indexers->get($indexerId)->isScheduled()) {
                throw new \RuntimeException('Set this launcher indexer to Update by Schedule before rebuilding.');
            }
            $alias = $this->settings->alias($type);
            $previous = $this->client->targets($alias);
            $index = $alias . '_v' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(6));
            $start = $this->watermark($type);
            $this->client->create($index, $this->mapping->definition($type));
            $after = 0;
            $expected = 0;
            while ($ids = $this->documents->nextIds($type, $after)) {
                $this->assertEnabled($type);
                $docs = $this->documents->read($type, $ids);
                $this->client->bulk($index, $docs, []);
                $expected += count($docs);
                $after = end($ids);
            }
            $this->client->refresh($index);
            if ($expected !== $this->client->count($index)) {
                throw new \RuntimeException('Launcher index build count mismatch.');
            }
            // Magento suspends the MView while full reindex runs. Replay the captured
            // changes before publication; Magento will safely replay any remaining changes.
            $end = $this->watermark($type);
            $db = $this->resource->getConnection();
            $changelog = $db->quoteIdentifier($this->changelog($type));
            while ($start < $end) {
                $rows = $db->fetchAll(
                    'SELECT version_id, entity_id FROM ' . $changelog .
                    ' WHERE version_id > ? AND version_id <= ? ORDER BY version_id LIMIT ' . Documents::BATCH,
                    [$start, $end],
                );
                if (!$rows) {
                    throw new \RuntimeException('Changelog changed during replay. Retry the full build.');
                }
                $start = (int) end($rows)['version_id'];
                $this->updateBatches($type, $index, array_column($rows, 'entity_id'));
            }
            $this->client->refresh($index);
            $this->assertEnabled($type);
            if ($this->client->targets($alias) !== $previous) {
                throw new \RuntimeException('Launcher alias changed during rebuild.');
            }
            $this->client->publish($alias, $index, $previous);
            // Previous and failed generations are intentionally retained for operator review.
        });
    }

    /**
     * Apply MView changes under the same lock used by rebuilds.
     *
     * @param string $type
     * @param array $ids
     */
    public function partial(string $type, array $ids): void
    {
        if (!$ids || !$this->settings->enabled($type) || !$this->settings->configured()) {
            return;
        }
        $this->locked($type, function () use ($type, $ids): void {
            if (!$this->indexers->get($this->settings->indexerId($type))->isScheduled()) {
                throw new \RuntimeException('Launcher catalog indexers require Update by Schedule.');
            }
            $targets = $this->client->targets($this->settings->alias($type));
            if (!$targets) {
                throw new \RuntimeException('Build the launcher catalog index before scheduled updates.');
            }
            $this->updateBatches($type, $targets[0], $ids);
        });
    }

    /**
     * Commerce campaign boundaries can change the active version without a source write.
     * Reconcile one logical-ID batch per enabled provider independently of core indexers.
     * The cursor advances only after the entire bulk operation succeeds.
     */
    public function reconcileVersioned(string $type): void
    {
        if (!$this->settings->versioned() || !$this->settings->enabled($type) ||
            !$this->settings->configured() ||
            !$this->indexers->get($this->settings->indexerId($type))->isScheduled()) {
            return;
        }
        $this->locked($type, function () use ($type): void {
            $targets = $this->client->targets($this->settings->alias($type));
            if (count($targets) !== 1) {
                return;
            }
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('webficial_launcher_index_state');
            $stateKey = 'stage-' . Settings::TYPES[$type];
            $state = $db->fetchRow(
                'SELECT cursor_id, ready FROM ' . $db->quoteIdentifier($table) . ' WHERE type = ?',
                [$stateKey],
            ) ?: ['cursor_id' => 0, 'ready' => 0];
            $ids = $this->documents->nextIds($type, (int) $state['cursor_id']);
            $this->assertEnabled($type);
            if ($ids) {
                // No descendant expansion here: the same sweep visits every versioned category.
                $this->writeBatch($type, $targets[0], $ids);
            }
            $complete = count($ids) < Documents::BATCH;
            $db->insertOnDuplicate($table, [
                'type' => $stateKey,
                'cursor_id' => $complete ? 0 : (int) end($ids),
                'ready' => $complete ? 1 : (int) $state['ready'],
            ], ['cursor_id', 'ready']);
        });
    }

    /**
     * Chunk first, then calculate deletes within the same chunk.
     *
     * @param string $type
     * @param string $index
     * @param array $ids
     */
    private function updateBatches(string $type, string $index, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
        foreach (array_chunk($ids, Documents::BATCH) as $batch) {
            $this->assertEnabled($type);
            $this->writeBatch($type, $index, $batch);
            if ($type === 'category-name') {
                foreach ($this->documents->descendantBatches($batch) as $descendants) {
                    $this->assertEnabled($type);
                    $this->writeBatch($type, $index, $descendants);
                }
            }
        }
    }

    /**
     * Reconcile missing source rows within this batch only.
     *
     * @param string $type
     * @param string $index
     * @param array $ids
     */
    private function writeBatch(string $type, string $index, array $ids): void
    {
        $docs = $this->documents->read($type, $ids);
        $this->client->bulk($index, $docs, array_values(array_diff($ids, array_keys($docs))));
    }

    /**
     * Abort an in-progress build if the provider becomes unavailable.
     *
     * @param string $type
     */
    private function assertEnabled(string $type): void
    {
        if (!$this->settings->enabled($type)) {
            throw new \RuntimeException('Launcher indexing was disabled during processing.');
        }
    }

    /**
     * Resolve the prefixed native MView change table.
     *
     * @param string $type
     */
    private function changelog(string $type): string
    {
        return $this->resource->getTableName($this->settings->indexerId($type) . '_cl');
    }

    /**
     * Capture the latest committed change version.
     *
     * @param string $type
     */
    private function watermark(string $type): int
    {
        $db = $this->resource->getConnection();
        return (int) $db->fetchOne('SELECT MAX(version_id) FROM ' . $db->quoteIdentifier($this->changelog($type)));
    }

    /**
     * Reject overlapping writers without advancing the MView cursor.
     *
     * @param string $type
     * @param callable $operation
     */
    private function locked(string $type, callable $operation): void
    {
        $lock = $this->settings->indexerId($type) . '_lock';
        if (!$this->locks->lock($lock, 0)) {
            // Throw so MView does not mark an unprocessed batch as completed.
            throw new \RuntimeException('Another launcher index operation is running. Retry later.');
        }
        try {
            $operation();
        } finally {
            $this->locks->unlock($lock);
        }
    }
}
