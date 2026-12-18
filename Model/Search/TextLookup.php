<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Search;

use Magento\Framework\App\ResourceConnection;
use Magento\Backend\Model\UrlInterface;
use Magento\Eav\Model\Config;
use Webficial\LauncherAdvanced\Model\OpenSearch\Documents;

/** Choose indexed text search or bounded EAV reads according to available keys. */
class TextLookup
{
    /** @var bool Whether the latest lookup used prefix coverage only. */
    private bool $prefixOnly = false;

    /**
     * Indicate whether the last search had indexed prefix coverage only.
     */
    public function isPrefixOnly(): bool
    {
        return $this->prefixOnly;
    }

    /**
     * Initialize the indexed text provider.
     *
     * @param ResourceConnection $resource
     * @param UrlInterface $url
     * @param Config $eav
     */
    public function __construct(
        private ResourceConnection $resource,
        private UrlInterface $url,
        private Config $eav,
        private ?VersionedRead $versioned = null,
        private ?Documents $documents = null,
    ) {
    }

    /**
     * Find matching records, or return null when the required index is unavailable.
     *
     * @param string $type
     * @param string $query
     */
    public function find(string $type, string $query): ?array
    {
        $this->prefixOnly = false;
        [
            'table' => $tableName,
            'id' => $id,
            'search_column' => $field,
            'label_column' => $label,
            'route' => $route,
            'route_param' => $param,
            'connection' => $connectionName,
        ] = Definitions::MAP[$type];
        if (preg_match('/^.{3}/us', $query) !== 1) {
            return [];
        }
        if ($this->versioned?->supports($type)) {
            if (in_array($type, ['product-name', 'category-name'], true)) {
                return $this->versionedNames($type, $query);
            }
            return $this->versioned->find($type, $query, true, 10);
        }
        $db = $this->resource->getConnection($connectionName);
        $table = $this->resource->getTableName($tableName, $connectionName);
        $eav = in_array($type, ['product-name', 'category-name'], true);
        $indexes = $db->getIndexList($table);
        $sql =
            'SELECT /*+ MAX_EXECUTION_TIME(1000) */ ' .
            $db->quoteIdentifier($id) .
            ', ' .
            $db->quoteIdentifier($label) .
            ' FROM ' .
            $db->quoteIdentifier($table);
        $bind = [];
        $indexName = null;
        foreach ($indexes as $index) {
            $columns = $index['COLUMNS_LIST'] ?? [];
            $leading = $eav ? ['attribute_id', 'store_id', 'value'] : [$field];
            if (strtolower((string) ($index['INDEX_METHOD'] ?? '')) === 'btree' &&
                array_slice($columns, 0, count($leading)) === $leading
            ) {
                $indexName = $index['KEY_NAME'];
                break;
            }
        }
        if ($eav) {
            // Full-text indexes find words anywhere in a name, not just at its beginning.
            foreach ($indexes as $index) {
                if (strtolower((string) ($index['INDEX_TYPE'] ?? '')) !== 'fulltext' ||
                    ($index['COLUMNS_LIST'] ?? []) !== ['value']
                ) {
                    continue;
                }
                $entity = $type === 'product-name' ? 'catalog_product' : 'catalog_category';
                $attribute = $this->eav->getAttribute($entity, 'name');
                if (!$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
                    return null;
                }
                preg_match_all('/[\p{L}\p{N}]+/u', $query, $matches);
                $terms = $matches[0];
                if (!$terms || count($terms) > 12) {
                    return [];
                }
                $boolean = implode(' ', array_map(static fn($term) => '+' . $term . '*', $terms));
                $rows = $db->fetchAll(
                    $sql .
                        ' WHERE MATCH (`value`) AGAINST (? IN BOOLEAN MODE)' .
                        ' AND attribute_id = ? AND store_id = 0 LIMIT 10',
                    [$boolean, (int) $attribute->getId()],
                );
                return $this->results($rows, $type, $id, $label, $route, $param);
            }
            // Try a complete, bounded name set even when a prefix index exists.
            $rows = $this->smallCatalog($db, $table, $indexes, $query, $type);
            if ($rows !== null) {
                return $this->results($rows, $type, $id, $label, $route, $param);
            }
            if ($indexName === null) {
                return null;
            }
            // Preserve existing indexed prefix search for large catalogs; disclose limited coverage.
            $this->prefixOnly = true;
        }
        if ($indexName !== null) {
            $sql .= ' FORCE INDEX (' . $db->quoteIdentifier($indexName) . ') WHERE ';
            if ($eav) {
                $entity = $type === 'product-name' ? 'catalog_product' : 'catalog_category';
                $attribute = $this->eav->getAttribute($entity, 'name');
                if (!$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
                    return null;
                }
                $sql .= 'attribute_id = ? AND store_id = 0 AND ';
                $bind[] = (int) $attribute->getId();
            }
            $sql .= $db->quoteIdentifier($field) . " LIKE ? ESCAPE '!'";
            $bind[] = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        } elseif (!$eav) {
            // Reuse native CMS or customer-grid FULLTEXT index if it covers the requested field.
            // Matching may include other columns in that index, e.g. CMS content.
            $fulltext = null;
            foreach ($indexes as $index) {
                if (strtolower((string) ($index['INDEX_TYPE'] ?? '')) === 'fulltext' &&
                    in_array($field, $index['COLUMNS_LIST'] ?? [], true)
                ) {
                    $fulltext = $index['COLUMNS_LIST'];
                    break;
                }
            }
            if (!$fulltext) {
                return null;
            }
            preg_match_all('/[\p{L}\p{N}]{3,}/u', $query, $matches);
            $terms = array_slice($matches[0], 0, 6);
            if (!$terms) {
                return [];
            }
            $sql .=
                ' WHERE MATCH (' .
                implode(', ', array_map([$db, 'quoteIdentifier'], $fulltext)) .
                ') AGAINST (? IN BOOLEAN MODE)';
            $bind[] = implode(' ', array_map(static fn($term) => '+' . $term . '*', $terms));
        }
        $rows = $db->fetchAll($sql . ' LIMIT 10', $bind);
        return $this->results($rows, $type, $id, $label, $route, $param);
    }

    /**
     * Guarded Commerce fallback: never load an unbounded versioned collection.
     * Larger catalogs need the dedicated OpenSearch index.
     */
    private function versionedNames(string $type, string $query): ?array
    {
        if (!$this->documents) {
            return null;
        }
        $cap = $type === 'product-name' ? 500 : 250;
        $ids = $this->versioned->catalogIds($type, 0, $cap + 1);
        if (count($ids) > $cap) {
            return null;
        }
        $query = mb_strtolower($query, 'UTF-8');
        preg_match_all('/[\p{L}\p{N}]+/u', $query, $tokens);
        if (!$tokens[0] || count($tokens[0]) > 12) {
            return [];
        }
        $definition = Definitions::MAP[$type];
        $matches = [];
        foreach ($this->documents->read($type, $ids) as $id => $document) {
            $name = mb_strtolower($document['name'], 'UTF-8');
            $haystack = mb_strtolower($type === 'product-name'
                ? $document['name'] . ' ' . $document['sku']
                : $document['path_names'], 'UTF-8');
            foreach ($tokens[0] as $word) {
                if (!preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '/u', $haystack)) {
                    continue 2;
                }
            }
            $score = $name === $query ? 100 : (str_starts_with($name, $query) ? 80 :
                (str_contains($name, $query) ? 70 : 60));
            $matches[] = [
                'score' => $score,
                'item' => [
                    'id' => $type . ':' . $id,
                    'entityId' => $id,
                    'type' => $type,
                    'label' => $document['name'],
                    'subtitle' => ($type === 'product-name' ? 'SKU: ' . $document['sku'] : $document['path_names']) .
                        ' · ' . (string) __('ID: %1', $id),
                    'url' => $this->url->getUrl($definition['route'], [$definition['route_param'] => $id]),
                ],
            ];
        }
        usort($matches, static fn(array $a, array $b): int =>
            $b['score'] <=> $a['score'] ?: $a['item']['entityId'] <=> $b['item']['entityId']);
        return array_column(array_slice($matches, 0, 10), 'item');
    }

    /**
     * Read a bounded number of IDs, then use native unique EAV keys for names.
     *
     * Oversized catalogs fall back to the indexed prefix provider when available.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $db
     * @param string $table
     * @param array $indexes
     * @param string $query
     * @param string $type
     */
    private function smallCatalog($db, string $table, array $indexes, string $query, string $type): ?array
    {
        $key = null;
        foreach ($indexes as $index) {
            if (strtolower((string) ($index['INDEX_METHOD'] ?? '')) === 'btree' &&
                strtolower((string) ($index['INDEX_TYPE'] ?? '')) === 'unique' &&
                ($index['COLUMNS_LIST'] ?? []) === ['entity_id', 'attribute_id', 'store_id']
            ) {
                $key = $index['KEY_NAME'];
                break;
            }
        }
        if (!$key) {
            return null;
        }
        $entity = $type === 'product-name' ? 'catalog_product' : 'catalog_category';
        $cap = $type === 'product-name' ? 5000 : 1000;
        $entityTable = $this->resource->getTableName($entity . '_entity');
        $primary = $db->getIndexList($entityTable)['PRIMARY'] ?? null;
        if (!$primary || ($primary['COLUMNS_LIST'] ?? []) !== ['entity_id']) {
            return null;
        }
        $attribute = $this->eav->getAttribute($entity, 'name');
        if (!$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
            return null;
        }
        $ids = $db->fetchAll(
            'SELECT /*+ MAX_EXECUTION_TIME(750) */ entity_id FROM ' .
                $db->quoteIdentifier($entityTable) .
                ' FORCE INDEX (PRIMARY) ORDER BY entity_id LIMIT ' .
                ($cap + 1),
            [],
        );
        if (count($ids) > $cap) {
            return null;
        }
        if (!$ids) {
            return [];
        }
        $ids = array_map('intval', array_column($ids, 'entity_id'));
        $sql =
            'SELECT /*+ MAX_EXECUTION_TIME(750) */ entity_id, value FROM ' .
            $db->quoteIdentifier($table) .
            ' FORCE INDEX (' .
            $db->quoteIdentifier($key) .
            ') WHERE entity_id IN (' .
            implode(', ', array_fill(0, count($ids), '?')) .
            ') AND attribute_id = ? AND store_id = 0 LIMIT ' .
            $cap;
        $rows = $db->fetchAll($sql, [...$ids, (int) $attribute->getId()]);
        $normalize = static fn(string $value) => function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);
        $q = $normalize($query);
        preg_match_all('/[\p{L}\p{N}]+/u', $q, $tokens);
        $words = $tokens[0];
        if (!$words || count($words) > 12) {
            return [];
        }
        $matches = [];
        foreach ($rows as $row) {
            $name = $normalize((string) $row['value']);
            foreach ($words as $word) {
                if (!preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '/u', $name)) {
                    continue 2;
                }
            }
            $matches[] = [
                'row' => $row,
                'score' => $name === $q ? 100 : (str_starts_with($name, $q) ? 80 : (str_contains($name, $q) ? 70 : 60)),
            ];
        }
        usort(
            $matches,
            static fn($a, $b) => $b['score'] <=> $a['score'] ?:
            strcmp((string) $a['row']['value'], (string) $b['row']['value']) ?:
            (int) $a['row']['entity_id'] <=> (int) $b['row']['entity_id'],
        );
        return array_column(array_slice($matches, 0, 10), 'row');
    }

    /**
     * Add default-store category breadcrumbs to already authorized, limited results.
     *
     * @param array $items
     * @return array
     */
    public function withCategoryPaths(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (in_array($item['type'], ['category', 'category-name'], true)) {
                $ids[] = (int) $item['entityId'];
            }
        }
        if (!$ids) {
            return $items;
        }
        if ($this->versioned?->enabled() && $this->documents) {
            $docs = $this->documents->read('category-name', array_values(array_unique($ids)));
            foreach ($items as &$item) {
                $id = (int) $item['entityId'];
                if (in_array($item['type'], ['category', 'category-name'], true) && isset($docs[$id])) {
                    $item['label'] = $docs[$id]['name'];
                    $item['subtitle'] = $docs[$id]['path_names'] . ' · ' . (string) __('ID: %1', $id);
                }
            }
            unset($item);
            return $items;
        }
        $db = $this->resource->getConnection();
        $entityTable = $this->resource->getTableName('catalog_category_entity');
        $nameTable = $this->resource->getTableName('catalog_category_entity_varchar');
        $primary = $db->getIndexList($entityTable)['PRIMARY'] ?? [];
        if (($primary['COLUMNS_LIST'] ?? []) !== ['entity_id']) {
            return $items;
        }
        $key = null;
        foreach ($db->getIndexList($nameTable) as $index) {
            if (strtolower((string) ($index['INDEX_METHOD'] ?? '')) === 'btree' &&
                strtolower((string) ($index['INDEX_TYPE'] ?? '')) === 'unique' &&
                ($index['COLUMNS_LIST'] ?? []) === ['entity_id', 'attribute_id', 'store_id']
            ) {
                $key = $index['KEY_NAME'];
                break;
            }
        }
        $attribute = $this->eav->getAttribute('catalog_category', 'name');
        if (!$key || !$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
            return $items;
        }
        $ids = array_values(array_unique($ids));
        $rows = $db->fetchAll(
            'SELECT /*+ MAX_EXECUTION_TIME(750) */ entity_id, path FROM ' .
                $db->quoteIdentifier($entityTable) . ' FORCE INDEX (PRIMARY) WHERE entity_id IN (' .
                implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids,
        );
        $paths = [];
        $ancestorIds = [];
        foreach ($rows as $row) {
            $id = (int) $row['entity_id'];
            $path = (string) ($row['path'] ?? '');
            if (!preg_match('/^[1-9][0-9]*(?:\/[1-9][0-9]*)*$/D', $path)) {
                continue;
            }
            $parts = array_map('intval', explode('/', $path));
            if (count($parts) > 64 || end($parts) !== $id || !in_array($id, $ids, true)) {
                continue;
            }
            // Omit Magento's invisible global root, but retain each store root category.
            if ($parts[0] === 1 && count($parts) > 1) {
                array_shift($parts);
            }
            $paths[$id] = $parts;
            foreach ($parts as $part) {
                $ancestorIds[$part] = $part;
            }
        }
        if (!$ancestorIds) {
            return $items;
        }
        $ancestorIds = array_values($ancestorIds);
        $rows = $db->fetchAll(
            'SELECT /*+ MAX_EXECUTION_TIME(750) */ entity_id, value FROM ' .
                $db->quoteIdentifier($nameTable) . ' FORCE INDEX (' . $db->quoteIdentifier($key) .
                ') WHERE entity_id IN (' . implode(', ', array_fill(0, count($ancestorIds), '?')) .
                ') AND attribute_id = ? AND store_id = 0 LIMIT ' . count($ancestorIds),
            [...$ancestorIds, (int) $attribute->getId()],
        );
        $names = array_column($rows, 'value', 'entity_id');
        foreach ($items as &$item) {
            $id = (int) $item['entityId'];
            if (!in_array($item['type'], ['category', 'category-name'], true) || !isset($paths[$id])) {
                continue;
            }
            if ($item['type'] === 'category' && !empty($names[$id])) {
                $item['label'] = (string) $names[$id];
            }
            $segments = [];
            foreach ($paths[$id] as $part) {
                $segments[] = $part === $id ? $item['label'] :
                    (string) ($names[$part] ?? __('Category #%1', $part));
            }
            $item['subtitle'] = implode(' › ', $segments) . ' · ' . (string) __('ID: %1', $id);
        }
        unset($item);
        return $items;
    }

    /**
     * Convert database rows to Admin search results.
     *
     * @param array $rows
     * @param string $type
     * @param string $id
     * @param string $label
     * @param string $route
     * @param string $param
     */
    private function results(array $rows, string $type, string $id, string $label, string $route, string $param): array
    {
        $items = [];
        foreach ($rows as $row) {
            $entityId = (int) $row[$id];
            $items[] = [
                'id' => $type . ':' . $entityId,
                'entityId' => $entityId,
                'type' => $type,
                'label' => (string) $row[$label],
                'subtitle' => (string) __('ID: %1', $entityId),
                'url' => $this->url->getUrl($route, [$param => $entityId]),
            ];
        }
        return $items;
    }
}
