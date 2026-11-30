<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Search;

use Magento\Framework\App\ResourceConnection;
use Magento\Backend\Model\UrlInterface;

class IndexedLookup
{
    /** @var array<string, string|null> Index names keyed by table and lookup column. */
    private array $indexes = [];
    /**
     * Initialize the indexed identifier provider.
     *
     * @param ResourceConnection $resource
     * @param UrlInterface $url
     */
    public function __construct(private ResourceConnection $resource, private UrlInterface $url)
    {
    }

    /**
     * Choose a BTREE index whose leading column supports the lookup.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @param string $field
     * @param bool $orderedEmail
     */
    private function index($connection, string $table, string $field, bool $orderedEmail = false): ?string
    {
        $key = $table . ':' . $field . ($orderedEmail ? ':ordered' : '');
        if (!array_key_exists($key, $this->indexes)) {
            $this->indexes[$key] = null;
            foreach ($connection->getIndexList($table) as $index) {
                $columns = array_map('strtolower', $index['COLUMNS_LIST'] ?? []);
                $type = strtolower((string) ($index['INDEX_TYPE'] ?? ''));
                $method = strtolower((string) ($index['INDEX_METHOD'] ?? 'btree'));
                if (strtolower((string) ($columns[0] ?? '')) === strtolower($field) &&
                    $method === 'btree' &&
                    in_array($type, ['primary', 'unique', 'index', 'btree'], true)
                ) {
                    $name = $index['KEY_NAME'] ?? ($index['INDEX_NAME'] ?? null);
                    if (!is_string($name) || $name === '') {
                        continue;
                    }
                    // Email results must be ordered without sorting an arbitrary matching set.
                    // InnoDB appends the primary key to a single-column secondary index.
                    // Prefer an explicit (customer_email, entity_id) index when present.
                    if ($orderedEmail && count($columns) > 1 && $columns[1] !== 'entity_id') {
                        continue;
                    }
                    $this->indexes[$key] = $name;
                    if (!$orderedEmail || ($columns[1] ?? '') === 'entity_id') {
                        break;
                    }
                }
            }
        }
        return $this->indexes[$key];
    }

    /**
     * Find matching records, or return null when the required index is unavailable.
     *
     * @param string $type
     * @param string $query
     * @param bool $prefix
     * @param int $limit
     * @param int|null $parentId
     */
    public function find(string $type, string $query, bool $prefix, int $limit, ?int $parentId = null): ?array
    {
        [
            'table' => $tableName,
            'id' => $id,
            'search_column' => $field,
            'label_column' => $label,
            'route' => $route,
            'route_param' => $param,
            'connection' => $connectionName,
        ] = Definitions::MAP[$type];
        if ($type === 'email') {
            $prefix = false;
        }
        if ($parentId !== null) {
            $field = 'order_id';
            $query = (string) $parentId;
            $prefix = false;
        }
        if ($field === $id && in_array($field, ['entity_id', 'page_id', 'block_id'], true)) {
            if (!ctype_digit($query) || strlen($query) > 10 || (float) $query > 4294967295 || (float) $query < 1) {
                return [];
            }
            $prefix = false;
        }
        $db = $this->resource->getConnection($connectionName);
        $table = $this->resource->getTableName($tableName, $connectionName);
        $index = $this->index($db, $table, $field, $type === 'email');
        if ($index === null) {
            return null;
        }
        $columns = array_values(array_unique([$id, $label]));
        if (in_array($type, Definitions::SALES, true) || $type === 'email') {
            $columns[] = 'store_id';
        }
        if ($type === 'order' || $type === 'email' || $type === 'external-order') {
            $columns[] = 'status';
        }
        if ($type === 'email') {
            $columns[] = 'created_at';
            $columns[] = 'customer_is_guest';
        }
        if (in_array($type, ['customer', 'customer-id'], true)) {
            $columns[] = 'website_id';
        }
        // Explicit FORCE INDEX avoids a broad table scan chosen for a low-selectivity predicate.
        // All identifiers come from fixed definitions or database metadata, never request data.
        $select =
            'SELECT /*+ MAX_EXECUTION_TIME(750) */ ' .
            implode(', ', array_map([$db, 'quoteIdentifier'], $columns)) .
            ' FROM ' .
            $db->quoteIdentifier($table) .
            ' FORCE INDEX (' .
            $db->quoteIdentifier($index) .
            ') WHERE ' .
            $db->quoteIdentifier($field);
        if ($prefix) {
            $select .= " LIKE ? ESCAPE '!'";
            $query = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        } else {
            $select .= ' = ?';
        }
        if ($type === 'email') {
            $select .= ' ORDER BY ' . $db->quoteIdentifier('entity_id') . ' DESC';
        }
        $select .= ' LIMIT ' . max(1, min($limit, $type === 'email' ? 10 : 20));
        $rows = $db->fetchAll($select, [$query]);
        $results = [];
        foreach ($rows as $row) {
            $entityId = (int) $row[$id];
            $details = [(string) __('ID: %1', $entityId)];
            if (isset($row['store_id'])) {
                $details[] = (string) __('Store ID: %1', $row['store_id']);
            }
            if (isset($row['website_id'])) {
                $details[] = (string) __('Website ID: %1', $row['website_id']);
            }
            if (isset($row['status'])) {
                $details[] = (string) $row['status'];
            }
            if ($type === 'email') {
                if (!empty($row['created_at'])) {
                    $details[] = (string) __('Placed: %1 UTC', $row['created_at']);
                }
                if (isset($row['customer_is_guest'])) {
                    $details[] = (string) ((int) $row['customer_is_guest'] === 1 ? __('Guest') : __('Registered'));
                }
            }
            $results[] = [
                'id' => $type . ':' . $entityId,
                'entityId' => $entityId,
                'type' => $type,
                'label' => (string) $row[$label],
                'subtitle' => implode(' · ', $details),
                'url' => $this->url->getUrl($route, [$param => $entityId]),
            ];
        }
        return $results;
    }
}
