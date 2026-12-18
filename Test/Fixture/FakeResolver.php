<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class FakeResolver
{
    /** @var string */
    public string $engine = 'opensearch';
    public function __construct(public FakeRawEngine $raw)
    {
    }

    public function getCurrentEngine()
    {
        return $this->engine;
    }

    public function create()
    {
        return $this;
    }

    public function getOpenSearchClient()
    {
        return $this->raw;
    }
}
