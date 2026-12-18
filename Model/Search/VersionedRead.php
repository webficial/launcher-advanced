<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Search;

use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager;

/**
 * Use native, staging-aware collections for Commerce's versioned data.
 *
 * Business IDs are never confused with version-row IDs. No Commerce-only class
 * is a constructor dependency, so Magento Open Source can compile this module.
 */
class VersionedRead
{
    private const TABLES = [
        'catalog_product_entity' => ['entity_id', 'e'],
        'catalog_category_entity' => ['entity_id', 'e'],
        'cms_page' => ['page_id', 'main_table'],
        'cms_block' => ['block_id', 'main_table'],
    ];

    public function __construct(
        private Manager $modules,
        private ResourceConnection $resource,
        private UrlInterface $url,
        private ProductCollectionFactory $products,
        private CategoryCollectionFactory $categories,
        private PageCollectionFactory $pages,
        private BlockCollectionFactory $blocks,
    ) {
    }

    public function enabled(): bool
    {
        return $this->modules->isEnabled('Magento_Staging');
    }

    public function supports(string $type): bool
    {
        return $this->enabled() && (isset(self::TABLES[Definitions::MAP[$type]['table'] ?? '']) ||
            in_array($type, ['product-name', 'category-name'], true));
    }

    private function catalogTable(string $type): string
    {
        return match ($type) {
            'product-name' => 'catalog_product_entity',
            'category-name' => 'catalog_category_entity',
            default => throw new \InvalidArgumentException('Unknown catalog provider.'),
        };
    }

    /** Require a suitable leading B-tree rather than scanning versioned rows. */
    private function leadingKey(string $table, string $field): ?string
    {
        $db = $this->resource->getConnection();
        foreach ($db->getIndexList($this->resource->getTableName($table)) as $index) {
            if (strtolower((string) ($index['INDEX_METHOD'] ?? 'btree')) === 'btree' &&
                in_array(strtolower((string) ($index['INDEX_TYPE'] ?? '')), ['primary', 'unique', 'index', 'btree'], true) &&
                ($index['COLUMNS_LIST'][0] ?? '') === $field &&
                !empty($index['KEY_NAME'])) {
                return $index['KEY_NAME'];
            }
        }
        return null;
    }

    /**
     * Native collections join EAV values on the correct metadata link field
     * (row_id on Commerce). The explicit live-time guard additionally excludes
     * future preview versions from this normal Admin navigation surface.
     */
    private function collection(string $table)
    {
        $collection = match ($table) {
            'catalog_product_entity' => $this->products->create(),
            'catalog_category_entity' => $this->categories->create(),
            'cms_page' => $this->pages->create(),
            'cms_block' => $this->blocks->create(),
            default => throw new \InvalidArgumentException('Unsupported versioned table.'),
        };
        if (str_starts_with($table, 'catalog_')) {
            $collection->setStoreId(0);
            $collection->addAttributeToSelect('name');
        }
        $alias = self::TABLES[$table][1];
        $now = time();
        $collection->getSelect()->where($alias . '.created_in <= ?', $now)
            ->where($alias . '.updated_in > ?', $now);
        return $collection;
    }

    /**
     * Traverse stable logical IDs, including inactive versions for reconciliation.
     * Live reads subsequently discard records without a currently active version.
     */
    public function catalogIds(string $type, int $after, int $limit): array
    {
        $table = $this->catalogTable($type);
        $key = $this->leadingKey($table, 'entity_id');
        if (!$key) {
            throw new \RuntimeException('Missing versioned catalog entity ID index.');
        }
        $db = $this->resource->getConnection();
        return array_map('intval', $db->fetchCol(
            'SELECT DISTINCT entity_id FROM ' . $db->quoteIdentifier($this->resource->getTableName($table)) .
            ' FORCE INDEX (' . $db->quoteIdentifier($key) . ') WHERE entity_id > ? ORDER BY entity_id LIMIT ' .
            max(1, min(501, $limit)),
            [$after],
        ));
    }

    /** Fetch only requested business IDs with native current-version EAV joins. */
    public function catalogRows(string $type, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $table = $this->catalogTable($type);
        if (!$this->leadingKey($table, 'entity_id')) {
            throw new \RuntimeException('Missing versioned catalog entity ID index.');
        }
        $rows = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $batch) {
            $collection = $this->collection($table);
            $collection->addAttributeToFilter('entity_id', ['in' => $batch]);
            $collection->setPageSize(count($batch));
            foreach ($collection->getItems() as $item) {
                $id = (int) $item->getData('entity_id');
                if ($id <= 0 || !in_array($id, $batch, true) || isset($rows[$id])) {
                    continue;
                }
                $row = ['entity_id' => $id, 'name' => (string) $item->getData('name')];
                if ($type === 'product-name') {
                    $row['sku'] = (string) $item->getData('sku');
                    $row['type_id'] = (string) $item->getData('type_id');
                } else {
                    $row['path'] = (string) $item->getData('path');
                }
                $rows[$id] = $row;
            }
        }
        return array_values($rows);
    }

    /** A category path is a stable-ID path, not a version-row path. */
    public function descendants(string $path, string $after, int $limit): array
    {
        $table = 'catalog_category_entity';
        $key = $this->leadingKey($table, 'path');
        if (!$key) {
            throw new \RuntimeException('Missing category path index.');
        }
        $db = $this->resource->getConnection();
        $now = time();
        return $db->fetchAll(
            'SELECT entity_id, path FROM ' . $db->quoteIdentifier($this->resource->getTableName($table)) .
            ' FORCE INDEX (' . $db->quoteIdentifier($key) .
            ') WHERE path LIKE ? AND path > ? AND created_in <= ? AND updated_in > ? ORDER BY path LIMIT ' .
            max(1, min(500, $limit)),
            [$path . '/%', $after, $now, $now],
        );
    }

    /** Exact, prefix or native full-text search for currently active records. */
    public function find(string $type, string $query, bool $prefix, int $limit): ?array
    {
        $definition = Definitions::MAP[$type];
        $table = $definition['table'];
        $field = $definition['search_column'];
        if (!isset(self::TABLES[$table])) {
            return null;
        }
        $alias = self::TABLES[$table][1];
        $key = $this->leadingKey($table, $field);
        $collection = $this->collection($table);
        $select = $collection->getSelect();
        if ($key) {
            $select->where(
                $alias . '.' . $field . ($prefix ? " LIKE ? ESCAPE '!'" : ' = ?'),
                $prefix ? strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%' : $query,
            );
        } elseif ($prefix && in_array($type, ['page-title', 'block-title'], true)) {
            $db = $this->resource->getConnection();
            $columns = [];
            foreach ($db->getIndexList($this->resource->getTableName($table)) as $index) {
                if (strtolower((string) ($index['INDEX_TYPE'] ?? '')) === 'fulltext' &&
                    in_array($field, $index['COLUMNS_LIST'] ?? [], true)) {
                    $columns = $index['COLUMNS_LIST'];
                    break;
                }
            }
            if (!$columns) {
                return null;
            }
            preg_match_all('/[\p{L}\p{N}]{3,}/u', $query, $matches);
            $terms = array_slice($matches[0], 0, 6);
            if (!$terms) {
                return [];
            }
            $select->where(
                'MATCH (' . implode(', ', array_map(
                    static fn(string $column): string => $db->quoteIdentifier($alias . '.' . $column),
                    $columns,
                )) . ') AGAINST (? IN BOOLEAN MODE)',
                implode(' ', array_map(static fn(string $term): string => '+' . $term . '*', $terms)),
            );
        } else {
            return null;
        }
        $collection->setPageSize(max(1, min(20, $limit)));
        return $this->results($type, $collection);
    }

    /** Resolve authorized saved destinations in one bounded collection per group. */
    public function saved(string $type, array $ids): array
    {
        $definition = Definitions::MAP[$type];
        $table = $definition['table'];
        $id = $definition['id'];
        if (!$ids || !$this->leadingKey($table, $id)) {
            return [];
        }
        $collection = $this->collection($table);
        $collection->getSelect()->where(self::TABLES[$table][1] . '.' . $id . ' IN (?)', $ids);
        $collection->setPageSize(count($ids));
        return $this->results($type, $collection, true);
    }

    private function results(string $type, $collection, bool $saved = false): array
    {
        $definition = Definitions::MAP[$type];
        $items = [];
        foreach ($collection->getItems() as $row) {
            $id = (int) $row->getData($definition['id']);
            if ($id <= 0 || isset($items[$id])) {
                continue;
            }
            $label = (string) $row->getData($definition['label_column']);
            if ($type === 'category' || ($saved && $type === 'product-id')) {
                $label = (string) ($row->getData('name') ?: $label);
            }
            $items[$id] = [
                'id' => $type . ':' . $id,
                'entityId' => $id,
                'type' => $type,
                'label' => $label !== '' ? $label : (string) __('ID: %1', $id),
                'subtitle' => (string) __('ID: %1', $id),
                'url' => $this->url->getUrl($definition['route'], [$definition['route_param'] => $id]),
            ];
        }
        return array_values($items);
    }
}
