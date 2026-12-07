<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Search;

use Psr\Log\LoggerInterface;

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
     */
    public function __construct(
        private Access $access,
        private IndexedLookup $lookup,
        private TextLookup $text,
        private LoggerInterface $logger,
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
     * Run the allowed providers and build a bounded response.
     *
     * @param string $query
     * @param string $type
     */
    public function search(string $query, string $type): array
    {
        $query = trim($query);
        $allowed = $this->types();
        if ($query === '' ||
            strlen($query) > self::MAX_QUERY_BYTES ||
            preg_match('//u', $query) !== 1 ||
            ($type !== 'all' && !isset($allowed[$type]) && !isset($this->groups($allowed)[$type]))
        ) {
            return ['items' => [], 'notice' => (string) __('Invalid or unavailable search type.')];
        }
        if (strlen($query) < $this->access->minimum() && !ctype_digit($query)) {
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
        foreach ($targets as $target) {
            if (microtime(true) > $deadline) {
                $partial = true;
                break;
            }
            try {
                if (in_array($target, Definitions::TEXT, true)) {
                    $rows = $this->text->find($target, $query);
                    if ($rows === null) {
                        $missing[] = $target;
                        continue;
                    }
                    if ($this->text->isPrefixOnly()) {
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
                            'Orders by email needs a suitable database index. Ask your technical team to enable it.',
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
        $notices = [];
        if ($partial) {
            $notices[] = (string) __('Partial results. Narrow the search type and retry.');
        }
        if ($emailNotice !== '') {
            $notices[] = $emailNotice;
        }
        if ($prefixOnly) {
            $notices[] = (string) __(
                'Some catalog name searches are limited to names starting with your query. ' .
                    'Ask your technical team about full-text search.',
            );
        }
        if ($missing) {
            $notices[] =
                $type === 'all'
                    ? (string) __('Some search types are unavailable.')
                    : (string) __('Unavailable or unindexed search types: %1', implode(', ', array_unique($missing)));
        }

        $items = $this->limitResults($items, $query, $type);
        // Enrich only authorized category results after applying the global and group limits.
        try {
            $items = $this->text->withCategoryPaths($items);
        } catch (\Throwable $e) {
            $this->logger->warning('Launcher category path unavailable: ' . get_class($e));
        }
        return ['items' => $items, 'notice' => implode(' ', $notices)];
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
        if (!filter_var($query, FILTER_VALIDATE_EMAIL)) {
            usort($items, static function ($a, $b) use ($query) {
                $score = static fn($row) => strcasecmp($row['label'], $query) === 0
                    ? 2
                    : (stripos($row['label'], $query) === 0
                        ? 1
                        : 0);
                return $score($b) <=> $score($a);
            });
        }
        // Reserve room for multiple groups rather than letting a broad name search fill the list.
        foreach ($items as $row) {
            $group = $this->access->group($row['type']);
            $cap = $type === 'all' ? ($group === 'orders' && filter_var($query, FILTER_VALIDATE_EMAIL) ? 10 : 5) : 10;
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
