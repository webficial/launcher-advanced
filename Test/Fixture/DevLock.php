<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class DevLock
{
    /** @var bool */
    public bool $locked = false;
    public function lock($name, $timeout)
    {
        return !$this->locked && ($this->locked = true);
    }

    public function unlock($name)
    {
        $this->locked = false;
    }
}
