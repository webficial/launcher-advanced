<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Psr\Log\LoggerInterface;
use Webficial\LauncherAdvanced\Api\SearchEngineInterface;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Model\Search\Definitions;

/** Combine permitted catalog queries and verify ranked candidates against live EAV data. */
class Provider
{
    /**
     * Initialize catalog search and live validation.
     *
     * @param Settings $settings
     * @param SearchEngineInterface $client
     * @param Documents $documents
     * @param Mapping $mapping
     * @param Access $access
     * @param UrlInterface $url
     * @param CacheInterface $cache
     * @param LoggerInterface $logger
     * @param IndexerRegistry $indexers
     */
    public function __construct(
        private Settings $settings,
        private SearchEngineInterface $client,
        private Documents $documents,
        private Mapping $mapping,
        private Access $access,
        private UrlInterface $url,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private IndexerRegistry $indexers,
    ) {
    }

    /**
     * Check provider configuration and platform compatibility.
     *
     * @param string $type
     */
    public function enabled(string $type): bool
    {
        return $this->settings->enabled($type);
    }

    /**
     * Allow guarded SQL reads when the catalog engine is unavailable.
     */
    public function fallback(): bool
    {
        return $this->settings->fallback();
    }

    /**
     * Return null on unavailable index, [] for an actual empty query or denied scope.
     *
     * @param string $type
     * @param string $query
     */
    public function find(string $type, string $query): ?array
    {
        $results = $this->findMany([$type], $query);
        return array_key_exists($type, $results) ? $results[$type] : [];
    }

    /**
     * Submit only authorized enabled types in one request; keep independent result limits.
     *
     * @param array $types
     * @param string $query
     * @return array<string, array|null> Null signals unavailability. Empty arrays are definitive.
     */
    public function findMany(array $types, string $query): array
    {
        $results = [];
        preg_match_all('/[\p{L}\p{N}]+/u', $query, $tokens);
        if (strlen($query) > 128 || preg_match('/^.{3}/us', $query) !== 1 ||
            !$tokens[0] || count($tokens[0]) > 12) {
            return array_fill_keys($types, []);
        }
        $allowed = $this->access->types();
        $requests = [];
        $aliases = [];
        foreach (array_unique($types) as $type) {
            $results[$type] = [];
            if (!$this->enabled($type) || !isset($allowed[$type])) {
                continue;
            }
            $results[$type] = null;
            try {
                if (!$this->indexers->get($this->settings->indexerId($type))->isScheduled() ||
                    $this->cache->load($this->cacheKey($type))) {
                    continue;
                }
                $alias = $this->settings->alias($type);
                $requests[$alias] = $this->mapping->query($type, $query, $this->settings->fuzzy());
                $aliases[$type] = $alias;
            } catch (\Throwable $exception) {
                $this->unavailable($type, $exception);
            }
        }
        if (!$requests) {
            return $results;
        }
        try {
            $responses = $this->client->searchMany($requests);
        } catch (\Throwable $exception) {
            foreach ($aliases as $type => $alias) {
                $this->unavailable($type, $exception);
            }
            return $results;
        }
        foreach ($aliases as $type => $alias) {
            try {
                if (!isset($responses[$alias])) {
                    throw new \RuntimeException('Catalog sub-search unavailable.');
                }
                $results[$type] = $this->validate($type, $alias, $responses[$alias]);
            } catch (\Throwable $exception) {
                $this->unavailable($type, $exception);
            }
        }
        return $results;
    }

    /**
     * Keep independent failure cooldowns for each catalog type.
     *
     * @param string $type
     */
    private function cacheKey(string $type): string
    {
        return 'WEBFICIAL_LAUNCHER_OS_DOWN_' . strtoupper(str_replace('-', '_', $type));
    }

    /**
     * Briefly suspend failing searches without logging queries.
     *
     * @param string $type
     * @param \Throwable $exception
     */
    private function unavailable(string $type, \Throwable $exception): void
    {
        $this->logger->warning('Launcher Advanced OpenSearch unavailable: ' . $type . ' (' . get_class($exception) . ')');
        try {
            $this->cache->save('1', $this->cacheKey($type), [], 15);
        } catch (\Throwable $cacheError) {
            // Cache failure must not prevent a safe database fallback.
            $this->logger->warning('Launcher cooldown unavailable: ' . get_class($cacheError));
        }
    }

    /**
     * Discard stale, missing and foreign hits before creating Admin URLs.
     *
     * @param string $type
     * @param string $alias
     * @param array $hits
     */
    private function validate(string $type, string $alias, array $hits): array
    {
        $candidates = [];
        foreach (array_slice($hits, 0, 20) as $hit) {
            $source = $hit['_source'] ?? [];
            $id = (int) ($source['entity_id'] ?? 0);
            if ($id > 0 && (string) $id === (string) ($hit['_id'] ?? '') &&
                preg_match('/^' . preg_quote($alias, '/') . '_v[0-9]{14}_[a-f0-9]{12}$/D', $hit['_index'] ?? '')) {
                $candidates[$id] = $source;
            }
        }
        // Verify existence and unchanged matching text using bounded live reads.
        $live = $this->documents->read($type, array_keys($candidates));
        $definition = Definitions::MAP[$type];
        $items = [];
        foreach ($candidates as $id => $source) {
            $document = $live[$id] ?? null;
            if (!$document) {
                continue;
            }
            ksort($document);
            ksort($source);
            if ($document !== $source) {
                continue;
            }
            $items[] = [
                'id' => $type . ':' . $id,
                'entityId' => $id,
                'type' => $type,
                'label' => $document['name'],
                'subtitle' => ($type === 'product-name' ? 'SKU: ' . $document['sku'] . ' · ' :
                    $document['path_names'] . ' · ') . (string) __('ID: %1', $id),
                'url' => $this->url->getUrl($definition['route'], [$definition['route_param'] => $id]),
            ];
            if (count($items) >= 10) {
                break;
            }
        }
        return $items;
    }
}
