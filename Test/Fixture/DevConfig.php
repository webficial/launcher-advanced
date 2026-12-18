<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class DevConfig extends ScopeConfig
{
    public function isSetFlag($p)
    {
        return (bool) ($this->values[$p] ?? false);
    }
}
