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
    /** @var array */
    public array $state = [];
    /** @var array */
    public array $candidateIds = [];
    /** @var array */
    public array $writes = [];
    public function fetchRow($sql, $bind)
    {
        $this->calls[] = [$sql, $bind];
        return $this->state;
    }

    public function fetchCol($sql, $bind)
    {
        $this->calls[] = [$sql, $bind];
        return $this->candidateIds;
    }

    public function beginTransaction()
    {
    }

    public function commit()
    {
    }

    public function rollBack()
    {
    }

    public function delete($table, $where)
    {
        $this->writes[] = ['delete', $table, $where];
    }

    public function insertOnDuplicate($table, $payload, $fields)
    {
        $this->writes[] = ['upsert', $table, $payload, $fields];
    }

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
