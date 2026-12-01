<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\QueryDTO;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\DTO\XidDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\Repository\MySQLRepository;

class CompressedTransactionTest extends BaseCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb() || $this->checkForVersion(8.0)) {
            self::markTestSkipped('MySQL 8.0.20+ only');
        }
        if (!extension_loaded('zstd')) {
            self::markTestSkipped('ext-zstd is not installed');
        }
    }

    public function testShouldDecodeTheEventsOfACompressedTransaction(): void
    {
        $this->connection->executeStatement('CREATE TABLE test (id INT, data VARCHAR (50))');
        $this->connection->executeStatement('SET SESSION binlog_transaction_compression = ON');
        // what each event looked like, and where the checkpoint was, at the moment it was delivered
        $recorder = new class () extends EventSubscribers {
            /** @var list<array{string, string}> */
            public array $delivered = [];

            public function allEvents(EventDTO $event): void
            {
                $this->delivered[] = [
                    $event instanceof WriteRowsDTO ? (string)$event->values[0]['data'] : $event::class,
                    $event->getEventInfo()->binLogCurrent->getBinLogPosition(),
                ];
            }
        };
        $this->mySQLReplicationFactory?->registerSubscriber($recorder);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO test VALUES (1, \'first\')');
        $this->connection->executeStatement('INSERT INTO test VALUES (2, \'second\')');
        $this->connection->commit();
        // one instance: the repository closes the connection when it is destroyed
        $repository = new MySQLRepository($this->connection);
        $end = $repository->getMasterStatus()->position;

        $this->skipUntil(XidDTO::class);

        $delivered = array_column($recorder->delivered, 0);
        self::assertSame(
            [QueryDTO::class, TableMapDTO::class, 'first', TableMapDTO::class, 'second', XidDTO::class],
            array_slice($delivered, (int)array_search(TableMapDTO::class, $delivered, true) - 1)
        );
        $positions = array_column($recorder->delivered, 1);
        // the checkpoint moves only with the XID that completes the payload
        self::assertSame($end, array_pop($positions));
        self::assertNotContains($end, $positions);
    }

    public function testShouldDecodeAPayloadSplitOverSeveralPackets(): void
    {
        ini_set('memory_limit', '1G');
        // hardly compressible, so the compressed payload is still larger than one 16 MiB packet
        $data = base64_encode(random_bytes(18 * 1024 * 1024));

        $this->connection->executeStatement('CREATE TABLE test (data LONGTEXT CHARACTER SET ascii)');
        $this->connection->executeStatement('SET SESSION binlog_transaction_compression = ON');
        $this->connection->executeStatement('INSERT INTO test VALUES (?)', [$data]);

        $event = $this->skipUntil(WriteRowsDTO::class);

        self::assertGreaterThan(16 * 1024 * 1024, $event->getEventInfo()->size);
        self::assertTrue($data === $event->values[0]['data']);
    }
}
