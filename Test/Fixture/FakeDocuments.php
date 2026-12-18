<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

use Generator;
use Webficial\LauncherAdvanced\Model\OpenSearch\Documents;

class FakeDocuments extends Documents
{
    /** @var array */
    public array $source = [];
    /** @var array */
    public array $children = [];
    /** @var int */
    public int $reads = 0;
    public function __construct()
    {
    }

    public function read(string $type, array $ids): array
    {
        $this->reads++;
        \check(count($ids) <= self::BATCH, 'document reads bounded');
        return array_intersect_key($this->source, array_flip($ids));
    }

    public function nextIds(string $type, int $after, ?string $path = null): array
    {
        $ids = array_filter(array_keys($this->source), static fn($id) => $id > $after);
        return array_slice(array_values($ids), 0, self::BATCH);
    }

    public function descendantBatches(array $ids): Generator
    {
        foreach ($ids as $id) {
            if (isset($this->children[$id])) {
                yield $this->children[$id];
            }
        }
    }
}
