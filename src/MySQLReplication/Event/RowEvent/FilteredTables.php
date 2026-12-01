<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

/**
 * Table ids whose TABLE_MAP was filtered out by the configuration. It tells a rows event the user does not want
 * from one whose table map is missing. Kept apart from the table map cache, which may drop entries.
 */
class FilteredTables
{
    /**
     * @var array<string, true>
     */
    private array $tableIds = [];

    public function add(string $tableId): void
    {
        $this->tableIds[$tableId] = true;
    }

    /**
     * Safe on ROTATE: no transaction spans two files, so every later rows event has its own TABLE_MAP first.
     */
    public function clear(): void
    {
        $this->tableIds = [];
    }

    public function has(string $tableId): bool
    {
        return isset($this->tableIds[$tableId]);
    }
}
