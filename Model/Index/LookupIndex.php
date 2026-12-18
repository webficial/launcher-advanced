<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Index;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Config\ScopeConfigInterface;

/** Launcher-owned lookup tables; never writes to a Magento source table. */
class LookupIndex
{
    public const SOURCES = [
        'email' => ['order_email', 'sales_order', 'customer_email', 'sales', 'orders'],
        'track' => ['track', 'sales_shipment_track', 'track_number', 'sales', 'shipments'],
    ];

    /**
     * Initialize optional sales lookups.
     *
     * @param ResourceConnection $resource
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private ResourceConnection $resource,
        private ScopeConfigInterface $config,
    ) {
    }

    /**
     * A provider requires both opt-in flags and an enabled entity-search group.
     *
     * @param string $type
     */
    public function enabled(string $type): bool
    {
        if (!isset(self::SOURCES[$type])) {
            return false;
        }
        $prefix = 'js_launcher_advanced/custom_index/';
        $group = self::SOURCES[$type][4];
        $mode = $this->config->getValue('js_launcher_advanced/search/' . $group);
        return (string) $this->config->getValue($prefix . 'enabled') === '1' &&
            (string) $this->config->getValue($prefix . str_replace('-', '_', $type)) === '1' &&
            $this->config->isSetFlag('js_launcher_advanced/options/enabled') &&
            $this->config->isSetFlag('js_launcher_advanced/options/entity_search_enabled') &&
            ($mode === null || $mode === '' || in_array($mode, ['auto', 'demand'], true));
    }

    /**
     * List the providers eligible for synchronization.
     */
    public function enabledTypes(): array
    {
        return array_values(array_filter(array_keys(self::SOURCES), [$this, 'enabled']));
    }

    /**
     * Resolve the physical table for a supported provider.
     *
     * @param string $type
     */
    public function table(string $type): string
    {
        return $this->resource->getTableName('webficial_launcher_' . self::SOURCES[$type][0]);
    }

    /**
     * Resolve the shared lookup cursor table.
     */
    public function stateTable(): string
    {
        return $this->resource->getTableName('webficial_launcher_index_state');
    }

    /**
     * Return the last committed cursor and readiness flag.
     *
     * @param string $type
     * @return array{cursor_id: int|string, ready: int|string}
     */
    public function state(string $type): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow(
            'SELECT cursor_id, ready FROM ' . $db->quoteIdentifier($this->stateTable()) . ' WHERE type = ?',
            [$type],
        ) ?: ['cursor_id' => 0, 'ready' => 0];
    }

    /**
     * Disabled providers must not even read their state table.
     *
     * @param string $type
     */
    public function ready(string $type): bool
    {
        return $this->enabled($type) && (bool) $this->state($type)['ready'];
    }

    /**
     * Invalidate only an enabled provider. Existing rows are reconciled, not truncated.
     *
     * @param string $type
     */
    public function reset(string $type): void
    {
        if (!$this->enabled($type)) {
            return;
        }
        $this->resource->getConnection()->insertOnDuplicate(
            $this->stateTable(),
            ['type' => $type, 'cursor_id' => 0, 'ready' => 0],
            ['cursor_id', 'ready'],
        );
    }

    /**
     * Process a bounded union of source and existing lookup IDs. Caller holds the sync lock.
     *
     * @param string $type
     * @param int $size
     */
    public function batch(string $type, int $size = 1000): bool
    {
        if (!$this->enabled($type)) {
            return true;
        }
        [, $sourceName, $field, $connection] = self::SOURCES[$type];
        $db = $this->resource->getConnection();
        $source = $this->resource->getConnection($connection);
        $sourceTable = $this->resource->getTableName($sourceName, $connection);
        $table = $this->table($type);
        $state = $this->state($type);
        $cursor = (int) $state['cursor_id'];
        $size = max(1, min(5000, $size));
        if (($source->getIndexList($sourceTable)['PRIMARY']['COLUMNS_LIST'] ?? []) !== ['entity_id']) {
            throw new \RuntimeException('Unsupported source primary key.');
        }
        $rows = $source->fetchAll(
            'SELECT entity_id, ' . $source->quoteIdentifier($field) .
            ' FROM ' . $source->quoteIdentifier($sourceTable) .
            ' FORCE INDEX (PRIMARY) WHERE entity_id > ? ORDER BY entity_id LIMIT ' . $size,
            [$cursor],
        );
        $oldRows = $db->fetchAll(
            'SELECT entity_id, ' . $db->quoteIdentifier($field) . ' FROM ' . $db->quoteIdentifier($table) .
            ' FORCE INDEX (PRIMARY) WHERE entity_id > ? ORDER BY entity_id LIMIT ' . $size,
            [$cursor],
        );
        $oldValues = array_column($oldRows, $field, 'entity_id');
        $oldIds = array_keys($oldValues);
        // Include stale IDs in pagination so even a mass deletion cannot cause an unbounded DELETE.
        $ids = array_values(array_unique(array_map('intval', array_merge(array_column($rows, 'entity_id'), $oldIds))));
        sort($ids, SORT_NUMERIC);
        $complete = count($ids) < $size;
        $ids = array_slice($ids, 0, $size);
        $last = $ids ? $ids[count($ids) - 1] : $cursor;
        $rows = array_filter($rows, static fn(array $row): bool => (int) $row['entity_id'] <= $last);
        $payload = [];
        foreach ($rows as $row) {
            if ($row[$field] !== null && $row[$field] !== '') {
                $payload[(int) $row['entity_id']] = ['entity_id' => (int) $row['entity_id'], $field => $row[$field]];
            }
        }
        $deleted = array_values(array_intersect($oldIds, array_diff($ids, array_keys($payload))));
        $changed = array_filter($payload, static fn(array $row): bool =>
            !isset($oldValues[$row['entity_id']]) || $oldValues[$row['entity_id']] !== $row[$field]);
        $db->beginTransaction();
        try {
            if ($deleted) {
                $db->delete($table, ['entity_id IN (?)' => $deleted]);
            }
            if ($changed) {
                $db->insertOnDuplicate($table, array_values($changed), [$field]);
            }
            $db->insertOnDuplicate($this->stateTable(), [
                'type' => $type, 'cursor_id' => $complete ? 0 : $last,
                'ready' => $complete ? 1 : (int) $state['ready'],
            ], ['cursor_id', 'ready']);
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
        return $complete;
    }
}
