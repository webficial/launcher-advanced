<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class ModuleManager
{
    public function __construct(public array $enabled = [])
    {
    }

    public function isEnabled($m)
    {
        return in_array($m, $this->enabled, true);
    }
}
