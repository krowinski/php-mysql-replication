<?php

declare(strict_types=1);

namespace MySQLReplication\BinLog;

use MySQLReplication\Gtid\Gtid;
use MySQLReplication\Gtid\GtidCollection;

/**
 * Follows the transactions in the stream and moves the checkpoint held by BinLogCurrent only when one ends,
 * so that resuming from it never starts in the middle of a transaction.
 */
class CheckpointTracker
{
    /**
     * MariaDB GTID event flag: the event group is a single statement with no terminating commit.
     */
    public const MARIADB_FL_STANDALONE = 1;

    private bool $inTransaction = false;
    private string $pendingGtid = '';
    private string $pendingMariaDbGtid = '';
    /** The executed set, kept parsed between transactions, and the string it was last written as. */
    private ?GtidCollection $executed = null;
    private string $executedString = '';

    public function gtid(string $gtid): void
    {
        $this->pendingGtid = $gtid;
    }

    /**
     * @param string $mariaDbGtid domain-server-sequence
     */
    public function mariaDbGtid(string $mariaDbGtid, int $flags): void
    {
        $this->pendingMariaDbGtid = $mariaDbGtid;
        // MariaDB writes no BEGIN query: the GTID event itself opens the transaction
        $this->inTransaction = ($flags & self::MARIADB_FL_STANDALONE) === 0;
    }

    public function query(BinLogCurrent $binLogCurrent, string $query, string $position): void
    {
        $statement = strtoupper(trim($query));

        // MySQL 8.0.21+ logs an atomic CREATE TABLE ... SELECT without BEGIN, and ends it with XID
        if ($statement === 'BEGIN'
            || str_starts_with($statement, 'XA START')
            || (str_contains($statement, 'CREATE TABLE') && str_ends_with($statement, 'START TRANSACTION'))
        ) {
            $this->inTransaction = true;

            return;
        }

        // COMMIT, ROLLBACK and their XA forms end a transaction
        if ($statement === 'COMMIT'
            || $statement === 'ROLLBACK'
            || str_starts_with($statement, 'XA COMMIT')
            || str_starts_with($statement, 'XA ROLLBACK')
        ) {
            $this->commit($binLogCurrent, $position);

            return;
        }

        $this->statement($binLogCurrent, $position);
    }

    /**
     * A statement that neither opens nor ends a transaction: outside of one (DDL) it is complete by itself.
     */
    public function statement(BinLogCurrent $binLogCurrent, string $position): void
    {
        if (!$this->inTransaction) {
            $this->commit($binLogCurrent, $position);
        }
    }

    public function commit(BinLogCurrent $binLogCurrent, string $position): void
    {
        if ((int)$position > 0) {
            $binLogCurrent->setBinLogPosition($position);
        }

        // an empty set means it is unknown: adding to it would produce a partial set that looks complete
        if ($this->pendingGtid !== '' && $binLogCurrent->getGtid() !== '') {
            if ($this->executed === null || $binLogCurrent->getGtid() !== $this->executedString) {
                $this->executed = GtidCollection::makeCollectionFromString($binLogCurrent->getGtid());
            }
            $this->executed->merge(new Gtid($this->pendingGtid));
            $this->executedString = (string)$this->executed;
            $binLogCurrent->setGtid($this->executedString);
        }

        if ($this->pendingMariaDbGtid !== '' && $binLogCurrent->getMariaDbGtid() !== '') {
            $binLogCurrent->setMariaDbGtid($this->mergeMariaDbGtid($binLogCurrent->getMariaDbGtid(), $this->pendingMariaDbGtid));
        }

        $this->reset();
    }

    public function rotate(BinLogCurrent $binLogCurrent, string $binFileName, string $position): void
    {
        $binLogCurrent->setBinFileName($binFileName);
        $binLogCurrent->setBinLogPosition($position);

        $this->reset();
    }

    /**
     * A MariaDB GTID position holds the last GTID of every replication domain.
     */
    private function mergeMariaDbGtid(string $position, string $gtid): string
    {
        $domains = [];
        foreach ([...explode(',', $position), $gtid] as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $domains[explode('-', $entry)[0]] = $entry;
            }
        }

        return implode(',', $domains);
    }

    private function reset(): void
    {
        $this->inTransaction = false;
        $this->pendingGtid = '';
        $this->pendingMariaDbGtid = '';
    }
}
