<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

use Magento\AdvancedSearch\Model\Client\ClientResolver;
use Webficial\LauncherAdvanced\Api\SearchEngineInterface;

/** Resolve the installed Magento OpenSearch client lazily; do not use storefront indexes. */
class Client implements SearchEngineInterface
{
    /** @var object|null Native client resolved on first use. */
    private ?object $client = null;

    /**
     * Initialize lazy client resolution.
     *
     * @param ClientResolver $resolver
     */
    public function __construct(private ClientResolver $resolver)
    {
    }

    /**
     * Reuse the configured Magento client throughout this request.
     */
    private function raw(): object
    {
        if ($this->client === null) {
            if ($this->resolver->getCurrentEngine() !== 'opensearch') {
                throw new \RuntimeException('Launcher Advanced requires Magento to be configured for OpenSearch.');
            }
            $adapter = $this->resolver->create();
            if (!is_callable([$adapter, 'getOpenSearchClient'])) {
                throw new \RuntimeException('Unsupported Magento OpenSearch client.');
            }
            $this->client = $adapter->getOpenSearchClient();
        }
        return $this->client;
    }

    /**
     * @inheritdoc
     */
    public function search(string $alias, array $body): array
    {
        $response = $this->raw()->search([
            'index' => $alias,
            'body' => $body,
            'allow_partial_search_results' => false,
            'client' => ['timeout' => 0.65, 'connect_timeout' => 0.3],
        ]);
        return $this->hits($response);
    }

    /**
     * @inheritdoc
     */
    public function searchMany(array $requests): array
    {
        if (count($requests) === 1) {
            $alias = array_key_first($requests);
            return [$alias => $this->search($alias, $requests[$alias])];
        }
        if (!$requests) {
            return [];
        }
        $body = [];
        foreach ($requests as $alias => $query) {
            $body[] = ['index' => $alias];
            $body[] = $query;
        }
        $response = $this->raw()->msearch([
            'body' => $body,
            'max_concurrent_searches' => 2,
            'client' => ['timeout' => 0.8, 'connect_timeout' => 0.3],
        ]);
        $results = [];
        foreach (array_keys($requests) as $position => $alias) {
            try {
                // A malformed sibling must not discard a valid catalog result.
                $entry = $response['responses'][$position] ?? null;
                $results[$alias] = is_array($entry) ? $this->hits($entry) : null;
            } catch (\RuntimeException $exception) {
                $results[$alias] = null;
            }
        }
        return $results;
    }

    /**
     * Reject partial results so callers can apply the fallback policy.
     *
     * @param array $response
     */
    private function hits(array $response): array
    {
        if (!empty($response['error']) || !empty($response['timed_out']) ||
            !empty($response['_shards']['failed']) || !isset($response['hits']['hits']) ||
            !is_array($response['hits']['hits']) || !array_is_list($response['hits']['hits'])) {
            throw new \RuntimeException('Catalog search was incomplete.');
        }
        return $response['hits']['hits'];
    }

    /**
     * @inheritdoc
     */
    public function create(string $index, array $body): void
    {
        $result = $this->raw()->indices()->create(['index' => $index, 'body' => $body]);
        if (empty($result['acknowledged'])) {
            throw new \RuntimeException('Index creation not acknowledged.');
        }
    }

    /**
     * @inheritdoc
     */
    public function targets(string $alias): array
    {
        $indices = $this->raw()->indices();
        if (!$indices->existsAlias(['name' => $alias])) {
            return [];
        }
        $targets = array_keys($indices->getAlias(['name' => $alias]));
        foreach ($targets as $target) {
            if (!preg_match('/^' . preg_quote($alias, '/') . '_v[0-9]{14}_[a-f0-9]{12}$/D', $target)) {
                throw new \RuntimeException('Unexpected alias target; refusing to modify it.');
            }
        }
        if (count($targets) > 1) {
            throw new \RuntimeException('Expected one launcher alias target.');
        }
        return $targets;
    }

    /**
     * @inheritdoc
     */
    public function bulk(string $index, array $documents, array $deleted): void
    {
        $body = [];
        foreach ($documents as $id => $document) {
            $body[] = ['index' => ['_id' => (string) $id]];
            $body[] = $document;
        }
        foreach ($deleted as $id) {
            $body[] = ['delete' => ['_id' => (string) $id]];
        }
        if (!$body) {
            return;
        }
        $response = $this->raw()->bulk(['index' => $index, 'body' => $body]);
        if (!isset($response['items']) || !is_array($response['items']) || !array_is_list($response['items']) ||
            count($response['items']) !== count($documents) + count($deleted)
        ) {
            throw new \RuntimeException('Incomplete launcher bulk response.');
        }
        $expected = array_merge(array_keys($documents), array_values($deleted));
        foreach ($response['items'] as $position => $item) {
            $operation = $position < count($documents) ? 'index' : 'delete';
            $result = $item[$operation] ?? null;
            // Require a receipt for this exact generation and ID before advancing MView.
            if (!isset($result['_id'], $result['_index'], $result['status']) ||
                $result['_id'] !== (string) $expected[$position] || $result['_index'] !== $index ||
                !is_int($result['status'])
            ) {
                throw new \RuntimeException('Unexpected launcher bulk response.');
            }
            $status = $result['status'];
            if (($status >= 200 && $status < 300 && !isset($result['error'])) ||
                ($operation === 'delete' && $status === 404 && !isset($result['error']))) {
                continue;
            }
            throw new \RuntimeException('Launcher bulk item failed (HTTP ' . $status . ').');
        }
    }

    /**
     * @inheritdoc
     */
    public function refresh(string $index): void
    {
        $response = $this->raw()->indices()->refresh(['index' => $index]);
        if (!empty($response['_shards']['failed'])) {
            throw new \RuntimeException('Launcher index refresh failed.');
        }
    }

    /**
     * @inheritdoc
     */
    public function count(string $index): int
    {
        $response = $this->raw()->count(['index' => $index]);
        if (!isset($response['count']) || !empty($response['_shards']['failed'])) {
            throw new \RuntimeException('Launcher index count failed.');
        }
        return (int) $response['count'];
    }

    /**
     * @inheritdoc
     */
    public function publish(string $alias, string $index, array $previous): void
    {
        $actions = [];
        foreach ($previous as $old) {
            $actions[] = ['remove' => ['index' => $old, 'alias' => $alias]];
        }
        $actions[] = ['add' => ['index' => $index, 'alias' => $alias]];
        $response = $this->raw()->indices()->updateAliases(['body' => ['actions' => $actions]]);
        if (empty($response['acknowledged'])) {
            throw new \RuntimeException('Alias switch not acknowledged.');
        }
    }
}
