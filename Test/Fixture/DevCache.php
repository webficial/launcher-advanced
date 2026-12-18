<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class DevCache
{
    /** @var array */
    public array $data = [];
    public function load($key)
    {
        return $this->data[$key] ?? false;
    }

    public function save($data, $key, $tags, $ttl)
    {
        $this->data[$key] = $data;
    }
}
