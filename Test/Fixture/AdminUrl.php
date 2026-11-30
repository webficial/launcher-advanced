<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class AdminUrl
{
    public function getUrl($route, $params = [])
    {
        return $route . '/' . http_build_query($params);
    }
}
