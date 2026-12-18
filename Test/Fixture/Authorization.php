<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class Authorization
{
    public function __construct(public array $denied = [])
    {
    }

    public function isAllowed($acl)
    {
        return !in_array($acl, $this->denied, true);
    }
}
