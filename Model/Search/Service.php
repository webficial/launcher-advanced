<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Search;

use Psr\Log\LoggerInterface;
use Webficial\LauncherAdvanced\Model\OpenSearch\Provider;

/** Coordinate authorized identifier, text and related-order results within a shared deadline. */
class Service
{
    public const MAX_QUERY_BYTES = 128;

    private const EXACT_ONLY = [
        'email',
        'customer',
        'track',
        'category',
        'product-id',
        'customer-id',
        'page-id',
        'block-id',
        'rma-id',
        'company-id',
    ];

    /**
     * Initialize the entity search service.
     *
     * @param Access $access
     * @param IndexedLookup $lookup
     * @param TextLookup $text
     * @param LoggerInterface $logger
     * @param Provider|null $openSearch
     */
    public function __construct(
        private Access $access,
        private IndexedLookup $lookup,
        private TextLookup $text,
        private LoggerInterface $logger,
        private ?Provider $openSearch = null,
    ) {
    }

    /**
     * List entity types available under the current configuration and ACLs.
     */
    public function types(): array
    {
        return $this->access->types();
    }

    /**
     * List groups that have at least one available provider.
     *
     * @param array|null $allowed
     */
    public function groups(?array $allowed = null): array
    {
        return $this->access->groups($allowed);
    }

    /**
     * Bound raw input consistently for HTTP requests and programmatic searches.
     *
     * @param string $query
     */
    public function validQuery(string $query): bool
    {
        return strlen($query) <= self::MAX_QUERY_BYTES &&
            !str_contains($query, "\0") && preg_match('//u', $query) === 1;
    }

    /**
     * Run the allowed providers and build a bounded response.
     *
     * @param string $query
     * @param string $type
     */
    public function search(string $query, string $type): array
    {
        // Reject malformed input before trimming can turn it into a valid identifier.
        if (!$this->validQuery($query)) {
            return ['items' => [], 'notice' => (string) __('Invalid or unavailable search type.')];
        }
        $query = trim($query);
        $allowed = $this->types();
        if ($query === '' ||
            ($type !== 'all' && !isset($allowed[$type]) && !isset($this->groups($allowed)[$type]))
        ) {
            return ['items' => [], 'notice' => (string) __('Invalid or unavailable search type.')];
        }
        if (mb_strlen($query, 'UTF-8') < $this->access->minimum() && !ctype_digit($query)) {
            return ['items' => [], 'notice' => (string) __('Enter more characters to search.')];
        }
        if (in_array($type, ['email', 'customer'], true) && !filter_var($query, FILTER_VALIDATE_EMAIL)) {
            return ['items' => [], 'notice' => (string) __('Enter a complete email address.')];
        }
        $targets = $this->targets($query, $type, $allowed);
        $items = [];
        $missing = [];
        $orderIds = [];
        $emailNotice = '';
        $deadline = microtime(true) + 1.5;
        $partial = false;
        $prefixOnly = [];
        $catalogFallback = false;
        $engineResults = null;
        foreach ($targets as $target) {
            if (microtime(true) > $deadline) {
                $partial = true;
                break;
            }
            try {
                if (in_array($target, Definitions::TEXT, true)) {
                    $useEngine = $this->openSearch !== null && $this->openSearch->enabled($target);
                    if ($useEngine && $engineResults === null) {
                        $engineTargets = array_values(array_filter(
                            $targets,
                            fn(string $candidate): bool => $this->openSearch->enabled($candidate),
                        ));
                        $engineResults = $this->openSearch->findMany($engineTargets, $query);
                    }
                    $rows = $useEngine ? ($engineResults[$target] ?? null) : null;
                    $usingDatabase = !$useEngine || ($rows === null && $this->openSearch->fallback());
                    if ($usingDatabase) {
                        $catalogFallback = $catalogFallback || $useEngine;
                        $rows = $this->text->find($target, $query);
                    }
                    if ($rows === null) {
                        $missing[] = $target;
                        continue;
                    }
                    if ($usingDatabase && $this->text->isPrefixOnly()) {
                        $prefixOnly[] = $target;
                    }
                    foreach ($rows as $row) {
                        $this->add($items, $row);
                    }
                    continue;
                }
                $rows = $this->lookup->find($target, $query, false, $target === 'email' ? 10 : 5);
                if ($rows === null) {
                    if ($target === 'email') {
                        $emailNotice = (string) __(
                            'Orders by email needs a ready custom index or a suitable native index.',
                        );
                    } else {
                        $missing[] = $target;
                    }
                    continue;
                }
                if (!$rows &&
                    ($type !== 'all' || $target === 'company-name') &&
                    strlen($query) >= 3 &&
                    !in_array($target, self::EXACT_ONLY, true)
                ) {
                    $rows = $this->lookup->find($target, $query, true, 10) ?? [];
                } elseif ($target === 'order') {
                    $orderIds = array_column($rows, 'entityId');
                }
                foreach ($rows as $row) {
                    $this->add($items, $row);
                }
            } catch (\Throwable $e) {
                if ($target === 'email') {
                    $emailNotice = (string) __(
                        'Orders by email could not be searched. Ask your technical team to check the logs.',
                    );
                } else {
                    $missing[] = $target;
                }
                $this->logger->warning('Launcher provider unavailable: ' . $target . ' (' . get_class($e) . ')');
            }
        }
        // Expand a single exact order only. Never fan out from an ambiguous prefix.
        if (count($orderIds) === 1) {
            foreach (['invoice', 'shipment', 'creditmemo', 'rma'] as $child) {
                if (!isset($allowed[$child]) || !$this->access->related($child)) {
                    continue;
                }
                if (microtime(true) > $deadline) {
                    $partial = true;
                    break;
                }
                try {
                    $rows = $this->lookup->find($child, '', false, 3, $orderIds[0]);
                    if ($rows === null) {
                        $missing[] = $child;
                    }
                    foreach ($rows ?? [] as $row) {
                        $this->add($items, $row);
                    }
                } catch (\Throwable $e) {
                    $missing[] = $child;
                }
            }
        }
        $items = $this->limitResults($items, $query, $type);
        $items = $this->enrichCategories($items, isset($engineResults['category-name']));
        return [
            'items' => $items,
            'notice' => $this->notice($type, $catalogFallback, $partial, $emailNotice, $prefixOnly, $missing),
        ];
    }

    /**
     * Keep provider details out of the combined search warning.
     *
     * @param string $type
     * @param bool $catalogFallback
     * @param bool $partial
     * @param string $emailNotice
     * @param array $prefixOnly
     * @param array $missing
     */
    private function notice(
        string $type,
        bool $catalogFallback,
        bool $partial,
        string $emailNotice,
        array $prefixOnly,
        array $missing
    ): string {
        $notices = [];
        if ($catalogFallback) {
            $notices[] = (string) __('Catalog OpenSearch unavailable; using safe database search.');
        }
        if ($partial) {
            $notices[] = (string) __('Partial results. Narrow the search type and retry.');
        }
        if ($emailNotice !== '') {
            $notices[] = $emailNotice;
        }
        if ($prefixOnly) {
            $notices[] = (string) __(
                'Some catalog name searches are limited to names starting with your query. ' .
                    'Enable and build the catalog OpenSearch index for wider word search.',
            );
        }
        if ($missing) {
            $notices[] =
                $type === 'all'
                    ? (string) __('Some search types are unavailable.')
                    : (string) __('Unavailable or unindexed search types: %1', implode(', ', array_unique($missing)));
        }
        return implode(' ', $notices);
    }

    /**
     * Skip redundant path and name reads for live-verified catalog hits.
     *
     * @param array $items
     * @param bool $hasCatalogPaths
     */
    private function enrichCategories(array $items, bool $hasCatalogPaths): array
    {
        $types = array_column($items, 'type');
        if (!in_array('category', $types, true) &&
            ($hasCatalogPaths || !in_array('category-name', $types, true))
        ) {
            return $items;
        }
        try {
            return $this->text->withCategoryPaths($items);
        } catch (\Throwable $e) {
            $this->logger->warning('Launcher category path unavailable: ' . get_class($e));
            return $items;
        }
    }

    /**
     * Rank results and reserve space for multiple entity groups.
     *
     * @param array $items
     * @param string $query
     * @param string $type
     */
    private function limitResults(array $items, string $query, string $type): array
    {
        $counts = [];
        $selected = [];
        $items = array_values($items);
        $email = filter_var($query, FILTER_VALIDATE_EMAIL) !== false;
        if (!$email) {
            // Stable sorting preserves provider relevance among equally strong labels.
            $score = static function (array $row) use ($query): int {
                if (strcasecmp($row['label'], $query) === 0) {
                    return 2;
                }
                return stripos($row['label'], $query) === 0 ? 1 : 0;
            };
            usort($items, static fn(array $a, array $b): int => $score($b) <=> $score($a));
        }
        // Reserve room for multiple groups rather than letting a broad name search fill the list.
        foreach ($items as $row) {
            $group = $this->access->group($row['type']);
            $cap = $type === 'all' && !($email && $group === 'orders') ? 5 : 10;
            if (($counts[$group] ?? 0) >= $cap) {
                continue;
            }
            $counts[$group] = ($counts[$group] ?? 0) + 1;
            $selected[] = $row;
            if (count($selected) >= 20) {
                break;
            }
        }
        return $selected;
    }

    /**
     * Keep the first result for an entity within its group.
     *
     * @param array $items
     * @param array $row
     */
    private function add(array &$items, array $row): void
    {
        $group = $this->access->group($row['type']);
        $key = $group . ':' . $row['entityId'];
        // Keep exact identifier result when already found; avoid duplicate modes for one record.
        if (!isset($items[$key])) {
            $items[$key] = $row;
        }
    }

    /**
     * Choose the permitted providers and their search order.
     *
     * @param string $query
     * @param string $type
     * @param array $allowed
     */
    private function targets(string $query, string $type, array $allowed): array
    {
        if ($type !== 'all' && isset($allowed[$type])) {
            return [$type];
        }
        if ($type === 'all' && !$this->access->automatic()) {
            return [];
        }
        if (filter_var($query, FILTER_VALIDATE_EMAIL)) {
            $priority = ['email', 'customer'];
        } elseif (ctype_digit($query)) {
            $priority = [
                'order',
                'invoice',
                'shipment',
                'creditmemo',
                'rma',
                'sku',
                'product-id',
                'customer-id',
                'category',
                'page-id',
                'block-id',
                'rma-id',
                'company-id',
                'track',
                'external-order',
            ];
        } else {
            $priority = [
                'customer-name',
                'category-name',
                'product-name',
                'page-title',
                'block-title',
                'company-name',
                'sku',
                'order',
                'invoice',
                'shipment',
                'creditmemo',
                'rma',
                'track',
                'page',
                'block',
                'external-order',
            ];
            if (preg_match('/\d/', $query)) {
                $priority = array_values(
                    array_unique(
                        array_merge(
                            ['sku', 'order', 'invoice', 'shipment', 'creditmemo', 'rma', 'track', 'external-order'],
                            $priority,
                        ),
                    ),
                );
            }
        }
        if ($type !== 'all' && !filter_var($query, FILTER_VALIDATE_EMAIL)) {
            // A selected group is an explicit search; include its relevant name/identifier providers.
            $priority = array_values(array_unique(array_merge($priority, Definitions::GROUPS[$type] ?? [])));
            $priority = array_values(
                array_filter($priority, static fn($target) => !in_array($target, ['email', 'customer'], true)),
            );
        }
        return array_values(
            array_filter($priority, function ($target) use ($type, $allowed) {
                $group = $this->access->group($target);
                return isset($allowed[$target]) &&
                    ($type === 'all' ? $this->access->mode($group) === 'auto' : $group === $type);
            }),
        );
    }
}
