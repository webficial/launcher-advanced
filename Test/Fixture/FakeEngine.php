<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

use RuntimeException;
use Webficial\LauncherAdvanced\Api\SearchEngineInterface;

class FakeEngine implements SearchEngineInterface
{
    /** @var array */
    public array $aliases = [];
    /** @var array */
    public array $indexes = [];
    /** @var array */
    public array $calls = [];
    /** @var array */
    public array $hits = [];
    /** @var bool */
    public bool $fail = false;
    public function search(string $alias, array $body): array
    {
        $this->calls[] = ['search', $alias];
        if ($this->fail) {
            throw new RuntimeException('failure');
        }
        return $this->hits;
    }

    public function searchMany(array $requests): array
    {
        $this->calls[] = ['multi', array_keys($requests)];
        if ($this->fail) {
            throw new RuntimeException('failure');
        }
        return array_fill_keys(array_keys($requests), $this->hits);
    }

    public function create(string $index, array $body): void
    {
        $this->indexes[$index] = [];
    }

    public function targets(string $alias): array
    {
        return $this->aliases[$alias] ?? [];
    }

    public function bulk(string $index, array $documents, array $deleted): void
    {
        if ($this->fail) {
            throw new RuntimeException('bulk failure');
        }
        $this->calls[] = ['bulk', $index, count($documents), $deleted];
        $this->indexes[$index] = array_replace($this->indexes[$index] ?? [], $documents);
        foreach ($deleted as $id) {
            unset($this->indexes[$index][$id]);
        }
    }

    public function refresh(string $index): void
    {
    }

    public function count(string $index): int
    {
        return count($this->indexes[$index]);
    }

    public function publish(string $alias, string $index, array $previous): void
    {
        $this->aliases[$alias] = [$index];
    }
}
