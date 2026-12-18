<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class ScopeConfig
{
    public function __construct(public bool $restricted = false, public array $values = [])
    {
    }

    public function getValue($p)
    {
        return $this->values[$p] ?? null;
    }

    public function isSetFlag($p)
    {
        return str_ends_with($p, '/enabled') || str_ends_with($p, 'entity_search_enabled') || $this->restricted;
    }
}
