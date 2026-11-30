<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Fixture;

class RecordingDatabase
{
    /** @var array Test database calls. */
    public array $calls = [];
    /** @var array Test database indexes. */
    public array $indexes = [];
    /** @var array Test database rows. */
    public array $rows = [];
    /** @var array Test database queuedRows. */
    public array $queuedRows = [];
    public function getIndexList($table)
    {
        return $this->indexes[$table] ?? [];
    }
    public function quoteIdentifier($v)
    {
        return '`' . $v . '`';
    }
    public function fetchAll($sql, $bind)
    {
        $this->calls[] = [$sql, $bind];
        return $this->queuedRows ? array_shift($this->queuedRows) : $this->rows;
    }
}
