<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\DTO\XidDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\Event\UndecodableEventException;
use MySQLReplication\MySQLReplicationFactory;
use MySQLReplication\Repository\MySQLRepository;

class UndecodableEventTest extends BaseCase
{
    private ?Connection $writer = null;

    protected function tearDown(): void
    {
        if ($this->writer !== null && $this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            $this->writer->executeStatement('SET GLOBAL log_bin_compress = OFF');
        }

        parent::tearDown();
    }

    public function testShouldStopOnACompressedChange(): void
    {
        $replication = $this->connectTo($this->newConfigBuilder());
        $this->writeCompressed('wanted');

        $this->expectException(UndecodableEventException::class);
        $this->consumeUntilWrite($replication, 'marker');
    }

    public function testShouldContinuePastACompressedChangeWhenAskedToSkip(): void
    {
        $replication = $this->connectTo($this->newConfigBuilder()->withSkipUndecodableEvents());
        $this->writeCompressed('wanted');

        self::assertSame(['marker'], $this->consumeUntilWrite($replication, 'marker'));
    }

    public function testShouldStopOnRowsWhoseTableMapWasNeverSeen(): void
    {
        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            self::markTestSkipped('MariaDB reports position 0 for events inside a transaction, there is none to resume from');
        }

        $this->connection->executeStatement('CREATE TABLE marker (data VARCHAR (50))');
        $this->connection->executeStatement('INSERT INTO marker VALUES (\'lost\')');

        $event = $this->skipUntil(TableMapDTO::class);

        // a position between a TABLE_MAP and its rows, as an application could have saved it itself
        $resumed = $this->connectTo(
            $this->newConfigBuilder()
                ->withBinLogFileName($event->getEventInfo()->binLogCurrent->getBinFileName())
                ->withBinLogPosition($event->getEventInfo()->pos)
        );

        $this->expectException(UndecodableEventException::class);
        $this->expectExceptionMessage('no table map');
        $this->consumeUntilWrite($resumed, 'lost');
    }

    public function testShouldPassOverEveryKindOfRowsWithoutATableMapWhenAskedTo(): void
    {
        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            self::markTestSkipped('MariaDB reports position 0 for events inside a transaction, there is none to resume from');
        }
        $this->connection->executeStatement('CREATE TABLE marker (data VARCHAR (50))');
        $this->connection->executeStatement('INSERT INTO marker VALUES (\'seed\')');
        $this->skipUntil(TableMapDTO::class);
        $this->skipUntil(XidDTO::class);

        $positions = [];
        foreach (['INSERT INTO marker VALUES (\'x\')', 'UPDATE marker SET data = \'y\'', 'DELETE FROM marker'] as $statement) {
            $this->connection->executeStatement($statement);
            $positions[] = $this->skipUntil(TableMapDTO::class)->getEventInfo()->pos;
        }
        $file = $this->mySQLReplicationFactory->getBinLogCurrent()->getBinFileName();
        $this->connection->executeStatement('INSERT INTO marker VALUES (\'marker\')');

        // resume right after the TABLE_MAP of the insert, of the update and of the delete
        foreach ($positions as $number => $position) {
            $resumed = $this->connectTo(
                $this->newConfigBuilder()->withBinLogFileName($file)->withBinLogPosition($position)->withSkipUndecodableEvents(),
                660 + $number
            );

            self::assertContains('marker', $this->consumeUntilWrite($resumed, 'marker'));
        }
    }

    public function testShouldPassOverACompressedStatementWhenAskedTo(): void
    {
        if (!$this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            self::markTestSkipped('MariaDB only: compressed query events');
        }
        $this->connection->executeStatement('CREATE TABLE marker (data VARCHAR (50))');
        $replication = $this->connectTo($this->newConfigBuilder()->withSkipUndecodableEvents());

        $this->writer = DriverManager::getConnection($this->connection->getParams());
        $this->writer->executeStatement('SET GLOBAL log_bin_compress_min_len = 10');
        $this->writer->executeStatement('SET GLOBAL log_bin_compress = ON');
        $this->writer->executeStatement(
            'ALTER TABLE ' . $this->database . '.marker COMMENT \'' . str_repeat('compressed ', 30) . '\''
        );
        $this->writer->executeStatement('SET GLOBAL log_bin_compress = OFF');
        $end = (new MySQLRepository($this->writer))->getMasterStatus()->position;

        for ($i = 0; $i < 20 && $replication[0]->getBinLogCurrent()->getBinLogPosition() !== $end; ++$i) {
            $replication[0]->consume();
        }

        // the skipped statement still moves the checkpoint
        self::assertSame($end, $replication[0]->getBinLogCurrent()->getBinLogPosition());
    }

    private function writeCompressed(string $data): void
    {
        $serverInfo = $this->mySQLReplicationFactory?->getServerInfo();
        if (!$serverInfo?->isMariaDb()) {
            self::markTestSkipped('MariaDB only: MySQL compressed transactions are decoded');
        }

        $this->connection->executeStatement('CREATE TABLE marker (data VARCHAR (500))');
        $this->writer = DriverManager::getConnection($this->connection->getParams());
        $this->writer->executeStatement('SET GLOBAL log_bin_compress_min_len = 10');
        $this->writer->executeStatement('SET GLOBAL log_bin_compress = ON');
        $this->writer->executeStatement(
            'INSERT INTO ' . $this->database . '.marker VALUES (\'' . str_pad($data, 400, '.') . '\')'
        );
        $this->writer->executeStatement('SET GLOBAL log_bin_compress = OFF');
        $this->connection->executeStatement('INSERT INTO marker VALUES (\'marker\')');
    }

    /**
     * @return array{MySQLReplicationFactory, object{values: list<string>}}
     */
    private function connectTo(ConfigBuilder $configBuilder, int $slaveId = 668): array
    {
        $recorder = new class () extends EventSubscribers {
            /** @var list<string> */
            public array $values = [];

            public function onWrite(WriteRowsDTO $event): void
            {
                $this->values[] = (string)($event->values[0]['data'] ?? '');
            }
        };

        $factory = new MySQLReplicationFactory(
            $configBuilder
                ->withSlaveId($slaveId)
                ->withSlaveUuid('0015d2b6-8a06-4e5e-8c07-206ef3fbd' . $slaveId)
                ->withHeartbeatPeriod(1)
                ->build()
        );
        $factory->registerSubscriber($recorder);

        return [$factory, $recorder];
    }

    /**
     * @return list<string> values of the inserted rows received up to and including the marker
     */
    private function consumeUntilWrite(array $replication, string $marker): array
    {
        [$factory, $recorder] = $replication;
        for ($i = 0; $i < 40 && !in_array($marker, $recorder->values, true); ++$i) {
            $factory->consume();
        }

        return $recorder->values;
    }
}
