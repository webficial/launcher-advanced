<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class DevRegistry
{
    /** @var bool */
    public bool $scheduled = true;
    public function get($id)
    {
        return $this;
    }

    public function isScheduled()
    {
        return $this->scheduled;
    }
}
