<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class FakeRawEngine
{
    /** @var array */
    public array $bulkResponse = [];
    /** @var array */
    public array $multiResponse = [];
    /** @var array */
    public array $lastRequest = [];
    public function bulk($request)
    {
        $this->lastRequest = $request;
        return $this->bulkResponse;
    }

    public function msearch($request)
    {
        $this->lastRequest = $request;
        return $this->multiResponse;
    }
}
