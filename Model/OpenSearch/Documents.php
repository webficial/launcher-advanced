<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

use Magento\Framework\App\ResourceConnection;
use Magento\Eav\Model\Config;
use Webficial\LauncherAdvanced\Model\Search\VersionedRead;

/** Default-scope catalog documents; Commerce reads are staging-aware. No storefront visibility filtering. */
class Documents
{
    public const BATCH = 500;

    /**
     * Initialize default-scope catalog reads.
     *
     * @param ResourceConnection $resource
     * @param Config $eav
     */
    public function __construct(
        private ResourceConnection $resource,
        private Config $eav,
        private ?VersionedRead $versioned = null,
    ) {
    }

    /**
     * Native unique EAV key, required for bounded name lookups and source verification.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $db
     * @param string $table
     */
    private function nameKey($db, string $table): ?string
    {
        foreach ($db->getIndexList($table) as $index) {
            if (strtolower((string) ($index['INDEX_TYPE'] ?? '')) === 'unique' &&
                strtolower((string) ($index['INDEX_METHOD'] ?? 'btree')) === 'btree' &&
                ($index['COLUMNS_LIST'] ?? []) === ['entity_id', 'attribute_id', 'store_id']
            ) {
                return $index['KEY_NAME'];
            }
        }
        return null;
    }

    /**
     * Map a supported catalog provider to its EAV entity.
     *
     * @param string $type
     */
    private function entity(string $type): string
    {
        return match ($type) {
            'product-name' => 'catalog_product',
            'category-name' => 'catalog_category',
            default => throw new \InvalidArgumentException('Unknown catalog index.'),
        };
    }

    /**
     * Resolve the physical table for a supported provider.
     *
     * @param string $type
     */
    private function table(string $type): string
    {
        $table = $this->resource->getTableName($this->entity($type) . '_entity');
        $primary = $this->resource->getConnection()->getIndexList($table)['PRIMARY'] ?? [];
        if (($primary['COLUMNS_LIST'] ?? []) !== ['entity_id']) {
            throw new \RuntimeException('Unsupported versioned catalog schema.');
        }
        return $table;
    }

    /**
     * Read the next primary-key batch; no deep offsets or total catalog count.
     *
     * @param string $type
     * @param int $after
     */
    public function nextIds(string $type, int $after): array
    {
        if ($this->versioned?->enabled()) {
            return $this->versioned->catalogIds($type, $after, self::BATCH);
        }
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->table($type), ['entity_id'])
            ->where('entity_id > ?', $after)
            ->order('entity_id ASC')
            ->limit(self::BATCH);
        return array_map('intval', $db->fetchCol($select));
    }

    /**
     * Path-index cursor rather than repeated scans of the entity primary key.
     *
     * @param string $path
     * @param string $after
     */
    private function nextDescendants(string $path, string $after): array
    {
        if (!preg_match('/^[0-9]+(?:\/[0-9]+)*$/D', $path)) {
            throw new \RuntimeException('Invalid category path.');
        }
        if ($this->versioned?->enabled()) {
            return $this->versioned->descendants($path, $after, self::BATCH);
        }
        $db = $this->resource->getConnection();
        $table = $this->table('category-name');
        $key = null;
        foreach ($db->getIndexList($table) as $index) {
            if (strtolower((string) ($index['INDEX_METHOD'] ?? '')) === 'btree' &&
                ($index['COLUMNS_LIST'][0] ?? '') === 'path') {
                $key = $index['KEY_NAME'];
                break;
            }
        }
        if (!$key) {
            throw new \RuntimeException('Missing native category path index.');
        }
        return $db->fetchAll(
            'SELECT entity_id, path FROM ' . $db->quoteIdentifier($table) .
            ' FORCE INDEX (' . $db->quoteIdentifier($key) .
            ') WHERE path LIKE ? AND path > ? ORDER BY path LIMIT ' . self::BATCH,
            [$path . '/%', $after],
        );
    }

    /**
     * Read default names keyed by entity ID in bounded chunks.
     *
     * @param string $type
     * @param array $ids
     */
    private function names(string $type, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        if ($this->versioned?->enabled()) {
            return array_column($this->versioned->catalogRows($type, $ids), 'name', 'entity_id');
        }
        $db = $this->resource->getConnection();
        $entity = $this->entity($type);
        $table = $this->resource->getTableName($entity . '_entity_varchar');
        $key = $this->nameKey($db, $table);
        $attribute = $this->eav->getAttribute($entity, 'name');
        if (!$key || !$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
            throw new \RuntimeException('Unsupported catalog name schema.');
        }
        $names = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::BATCH) as $batch) {
            $rows = $db->fetchAll(
                'SELECT entity_id, value FROM ' . $db->quoteIdentifier($table) . ' FORCE INDEX (' .
                $db->quoteIdentifier($key) . ') WHERE entity_id IN (' .
                implode(',', array_fill(0, count($batch), '?')) . ') AND attribute_id = ? AND store_id = 0',
                [...$batch, (int) $attribute->getId()],
            );
            foreach ($rows as $row) {
                $names[(int) $row['entity_id']] = (string) $row['value'];
            }
        }
        return $names;
    }

    /**
     * Load the source fields needed for live document validation.
     *
     * @param string $type
     * @param array $ids
     */
    private function rows(string $type, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        if ($this->versioned?->enabled()) {
            return $this->versioned->catalogRows($type, $ids);
        }
        $db = $this->resource->getConnection();
        $columns = $type === 'product-name' ? 'entity_id, sku, type_id' : 'entity_id, path';
        return $db->fetchAll(
            'SELECT ' . $columns . ' FROM ' . $db->quoteIdentifier($this->table($type)) .
            ' FORCE INDEX (PRIMARY) WHERE entity_id IN (' .
            implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids,
        );
    }

    /**
     * Build documents only for this batch. Missing records are deliberately omitted.
     *
     * @param string $type
     * @param array $ids
     * @return array<int, array<string, int|string>> Documents keyed by entity ID.
     */
    public function read(string $type, array $ids): array
    {
        if (count($ids) > self::BATCH) {
            throw new \InvalidArgumentException('Catalog document batch too large.');
        }
        $rows = $this->rows($type, $ids);
        $names = $this->versioned?->enabled()
            ? array_column($rows, 'name', 'entity_id')
            : $this->names($type, array_column($rows, 'entity_id'));
        $paths = [];
        if ($type === 'category-name') {
            $ancestors = [];
            foreach ($rows as $row) {
                $id = (int) $row['entity_id'];
                $path = (string) $row['path'];
                if (!preg_match('/^[0-9]+(?:\/[0-9]+)*$/D', $path)) {
                    continue;
                }
                $parts = array_map('intval', explode('/', $path));
                if (count($parts) > 64 || end($parts) !== $id) {
                    continue;
                }
                if (count($parts) > 1 && $parts[0] === 1) {
                    array_shift($parts);
                }
                $paths[$id] = $parts;
                foreach ($parts as $part) {
                    $ancestors[$part] = $part;
                }
            }
            $names += $this->names($type, array_values(array_diff_key($ancestors, $names)));
        }
        $documents = [];
        foreach ($rows as $row) {
            $id = (int) $row['entity_id'];
            if (!isset($names[$id]) || trim($names[$id]) === '') {
                continue;
            }
            $document = ['entity_id' => $id, 'name' => $names[$id]];
            if ($type === 'product-name') {
                $document['sku'] = (string) $row['sku'];
                $document['type_id'] = (string) $row['type_id'];
            } else {
                if (!isset($paths[$id]) || $id === 1) {
                    continue;
                }
                $document['path'] = (string) $row['path'];
                $document['path_names'] = implode(' › ', array_map(
                    static fn(int $part): string => $names[$part] ?? ('#' . $part),
                    $paths[$id],
                ));
            }
            $documents[$id] = $document;
        }
        return $documents;
    }

    /**
     * An ancestor rename affects all descendants, even without a direct descendant save.
     *
     * @param array $ids
     */
    public function descendantBatches(array $ids): \Generator
    {
        $paths = array_column($this->rows('category-name', $ids), 'path');
        // Remove redundant nested roots when several ancestors changed in the same batch.
        sort($paths, SORT_STRING);
        $roots = [];
        foreach ($paths as $path) {
            foreach ($roots as $root) {
                if ($path === $root || str_starts_with($path, $root . '/')) {
                    continue 2;
                }
            }
            $roots[] = $path;
        }
        foreach ($roots as $path) {
            $after = $path;
            while ($batch = $this->nextDescendants($path, $after)) {
                yield array_map('intval', array_column($batch, 'entity_id'));
                $after = (string) end($batch)['path'];
            }
        }
    }
}
