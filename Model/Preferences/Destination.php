<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Preferences;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Eav\Model\Config as EavConfig;
use Webficial\LauncherAdvanced\Model\Navigation;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Model\Search\Definitions;
use Webficial\LauncherAdvanced\Model\Search\TextLookup;
use Webficial\LauncherAdvanced\Model\Search\VersionedRead;

class Destination
{
    // Canonical provider per group: aliases such as email, SKU and tracking share one saved reference.
    public const PROVIDERS = [
        'orders' => 'order', 'invoices' => 'invoice', 'shipments' => 'shipment',
        'creditmemos' => 'creditmemo', 'products' => 'product-id', 'customers' => 'customer-id',
        'categories' => 'category', 'pages' => 'page-id', 'blocks' => 'block-id',
        'returns' => 'rma-id', 'companies' => 'company-id',
    ];

    /**
     * Initialize permission-aware destination resolution.
     *
     * @param Navigation $navigation
     * @param Access $access
     * @param ResourceConnection $resource
     * @param UrlInterface $url
     * @param TextLookup $text
     * @param EavConfig $eav
     */
    public function __construct(
        private Navigation $navigation,
        private Access $access,
        private ResourceConnection $resource,
        private UrlInterface $url,
        private TextLookup $text,
        private EavConfig $eav,
        private ?VersionedRead $versioned = null,
    ) {
    }

    /**
     * Validate stable keys without accepting client-provided labels, URLs or user IDs.
     *
     * @param string $type
     * @param string $reference
     */
    public function valid(string $type, string $reference): bool
    {
        if ($type === 'menu' || $type === 'config') {
            return strlen($reference) <= 255 && preg_match('/^[a-zA-Z0-9_:\/.-]+$/D', $reference) === 1;
        }
        return isset(self::PROVIDERS[$type]) && preg_match('/^[1-9][0-9]{0,9}$/D', $reference) === 1 &&
            (float) $reference <= 4294967295;
    }

    /**
     * Resolve only permitted destinations, batching IDs by entity group.
     *
     * @param array $references
     */
    public function resolve(array $references): array
    {
        $requested = [];
        foreach ($references as $reference) {
            $type = (string) $reference['item_type'];
            $key = (string) $reference['reference_key'];
            if ($this->valid($type, $key)) {
                $requested[$type][$key] = $key;
            }
        }
        $resolved = [];
        if (isset($requested['menu']) || isset($requested['config'])) {
            foreach ($this->navigation->getItems() as $item) {
                $type = $item['type'];
                $key = substr($item['id'], strlen($type) + 1);
                if (isset($requested[$type][$key])) {
                    $resolved[$type . ':' . $key] = $item;
                }
            }
        }
        $allowed = $this->access->types();
        foreach (self::PROVIDERS as $group => $provider) {
            if (!isset($requested[$group], $allowed[$provider])) {
                continue;
            }
            $definition = Definitions::MAP[$provider];
            try {
                if ($this->versioned?->supports($provider)) {
                    $items = $this->versioned->saved($provider, array_values($requested[$group]));
                    if ($group === 'categories') {
                        $items = $this->text->withCategoryPaths($items);
                    }
                    foreach ($items as $item) {
                        $resolved[$group . ':' . $item['entityId']] = $item;
                    }
                    continue;
                }
                $db = $this->resource->getConnection($definition['connection']);
                $table = $this->resource->getTableName($definition['table'], $definition['connection']);
                $id = $definition['id'];
                // Do not use a non-unique or staging-versioned identifier.
                if (($db->getIndexList($table)['PRIMARY']['COLUMNS_LIST'] ?? []) !== [$id]) {
                    continue;
                }
                $label = $definition['label_column'];
                $columns = ['entity_id' => $id, 'label' => $label];
                if ($group === 'customers') {
                    $columns = ['entity_id' => $id, 'firstname', 'lastname'];
                }
                $select = $db->select()->from($table, $columns)
                    ->where($db->quoteIdentifier($id) . ' IN (?)', array_values($requested[$group]));
                $rows = $db->fetchAll($select);
                $names = $group === 'products' ? $this->productNames(array_column($rows, 'entity_id')) : [];
                $items = [];
                foreach ($rows as $row) {
                    $entityId = (int) $row['entity_id'];
                    $name = $group === 'customers'
                        ? trim((string) $row['firstname'] . ' ' . (string) $row['lastname'])
                        : (string) ($names[$entityId] ?? $row['label']);
                    $items[] = [
                        'id' => $provider . ':' . $entityId,
                        'type' => $provider,
                        'entityId' => $entityId,
                        'label' => $name !== '' ? $name : (string) __('ID: %1', $entityId),
                        'subtitle' => ($group === 'products' ? (string) __('SKU: %1', $row['label']) . ' · ' : '') .
                            (string) __('ID: %1', $entityId),
                        'url' => $this->url->getUrl($definition['route'], [$definition['route_param'] => $entityId]),
                    ];
                }
                if ($group === 'categories') {
                    $items = $this->text->withCategoryPaths($items);
                }
                foreach ($items as $item) {
                    $resolved[$group . ':' . $item['entityId']] = $item;
                }
            } catch (\Throwable $e) {
                // A missing optional table or incompatible schema must not expose stale records.
                continue;
            }
        }
        return $resolved;
    }

    /**
     * Read only the saved product IDs using the native EAV unique key; fall back to SKU.
     *
     * @param array $ids
     */
    private function productNames(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        try {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('catalog_product_entity_varchar');
            $attribute = $this->eav->getAttribute('catalog_product', 'name');
            if (!$attribute->getId() || $attribute->getBackendType() !== 'varchar') {
                return [];
            }
            foreach ($db->getIndexList($table) as $index) {
                if (strtolower((string) ($index['INDEX_TYPE'] ?? '')) === 'unique' &&
                    ($index['COLUMNS_LIST'] ?? []) === ['entity_id', 'attribute_id', 'store_id']
                ) {
                    $select = $db->select()->from($table, ['entity_id', 'value'])
                        ->where('entity_id IN (?)', $ids)
                        ->where('attribute_id = ?', (int) $attribute->getId())
                        ->where('store_id = ?', 0)
                        ->limit(count($ids));
                    $rows = $db->fetchAll($select);
                    return array_column($rows, 'value', 'entity_id');
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return [];
    }
}
