<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use Doctrine\DBAL\Exception;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\Gtid\GtidCollection;
use MySQLReplication\MySQLReplicationFactory;
use MySQLReplication\Repository\MySQLRepository;
use RuntimeException;

class CheckpointTest extends BaseCase
{
    private const CREATE_TABLE = 'CREATE TABLE test (id INT NOT NULL AUTO_INCREMENT, data VARCHAR (50) NOT NULL, PRIMARY KEY (id))';

    protected function tearDown(): void
    {
        // a prepared XA transaction survives a failed test and blocks DROP DATABASE in every later run
        try {
            $this->connection->executeStatement('XA ROLLBACK \'x\'');
        } catch (Exception) {
            // nothing was left prepared
        }

        parent::tearDown();
    }

    public function testShouldReceiveTheWholeTransactionWhenResumedAfterItsTableMap(): void
    {
        $this->connection->executeStatement(self::CREATE_TABLE);
        $this->connection->executeStatement('INSERT INTO test (data) VALUES(\'Hello\')');

        do {
            $event = $this->getEvent();
        } while (!$event instanceof TableMapDTO);
        $checkpoint = clone $this->mySQLReplicationFactory->getBinLogCurrent();

        $resumed = $this->connectAndRecord(
            (clone $this->configBuilder)
                ->withBinLogFileName($checkpoint->getBinFileName())
                ->withBinLogPosition($checkpoint->getBinLogPosition())
        );

        self::assertSame('Hello', $this->consumeUntilWriteRows($resumed)->values[0]['data']);
    }

    public function testShouldEndEveryKindOfTransactionAtTheEndOfTheBinLog(): void
    {
        $statements = [
            [self::CREATE_TABLE],
            ['BEGIN', 'INSERT INTO test (data) VALUES(\'a\')', 'SAVEPOINT a', 'INSERT INTO test (data) VALUES(\'b\')', 'ROLLBACK TO a', 'COMMIT'],
            ['XA START \'x\'', 'INSERT INTO test (data) VALUES(\'c\')', 'XA END \'x\'', 'XA PREPARE \'x\''],
            ['XA COMMIT \'x\''],
        ];

        // with GTID consistency MySQL allows CREATE TABLE ... SELECT only from 8.0.21
        $serverInfo = $this->mySQLReplicationFactory->getServerInfo();
        if ($serverInfo->isMariaDb()
            || version_compare($serverInfo->serverVersion, '8.0.21', '>=')
            || $this->connection->fetchOne('SELECT @@GLOBAL.enforce_gtid_consistency') !== 'ON'
        ) {
            $statements[] = ['CREATE TABLE test_copy AS SELECT * FROM test'];
        }

        [$replication] = $this->connectAndRecord(clone $this->configBuilder);

        // one instance for the whole test: the repository closes the connection when it is destroyed
        $repository = new MySQLRepository($this->connection);

        foreach ($statements as $transaction) {
            foreach ($transaction as $statement) {
                $this->connection->executeStatement($statement);
            }
            // SHOW MASTER STATUS or SHOW BINARY LOG STATUS, depending on the server version
            $end = $repository->getMasterStatus()->position;

            $this->consumeUntilCheckpoint($replication, $end);
        }
    }

    public function testShouldResumeFromTheExecutedGtidSet(): void
    {
        if ($this->mySQLReplicationFactory->getServerInfo()->isMariaDb()) {
            self::markTestSkipped('MySQL GTID only');
        }
        // off by default before MySQL 9: the CI workflow does not turn it on
        if ($this->connection->fetchOne('SELECT @@GLOBAL.gtid_mode') !== 'ON') {
            self::markTestSkipped('Needs gtid_mode=ON');
        }

        $replication = $this->connectAndRecord((clone $this->configBuilder)->withGtidAutoPosition());

        $this->connection->executeStatement(self::CREATE_TABLE);
        $this->connection->executeStatement('INSERT INTO test (data) VALUES(\'first\')');
        $this->connection->executeStatement('INSERT INTO test (data) VALUES(\'second\')');

        $executed = (string)GtidCollection::makeCollectionFromString(
            (string)$this->connection->fetchOne('SELECT @@GLOBAL.gtid_executed')
        );
        for ($i = 0; $i < 100 && $replication[0]->getBinLogCurrent()->getGtid() !== $executed; ++$i) {
            $replication[0]->consume();
        }
        self::assertSame($executed, $replication[0]->getBinLogCurrent()->getGtid());

        $this->connection->executeStatement('INSERT INTO test (data) VALUES(\'third\')');

        $resumed = $this->connectAndRecord($this->newConfigBuilder()->withGtid($executed));

        self::assertSame('third', $this->consumeUntilWriteRows($resumed)->values[0]['data']);
    }

    public function testShouldResumeFromTheMariaDbGtidOfSeveralDomains(): void
    {
        if (!$this->mySQLReplicationFactory->getServerInfo()->isMariaDb()) {
            self::markTestSkipped('MariaDB GTID only');
        }

        $this->connection->executeStatement(self::CREATE_TABLE);
        $this->insertInDomain(1, 'before');

        [$replication] = $this->connectAndRecord((clone $this->configBuilder)->withGtidAutoPosition());

        $this->insertInDomain(0, 'first');
        $this->insertInDomain(1, 'second');

        $executed = $this->sortedGtids((string)$this->connection->fetchOne('SELECT @@GLOBAL.gtid_current_pos'));
        for ($i = 0; $i < 20 && $this->sortedGtids($replication->getBinLogCurrent()->getMariaDbGtid()) !== $executed; ++$i) {
            $replication->consume();
        }
        self::assertGreaterThanOrEqual(2, count($executed));
        self::assertSame($executed, $this->sortedGtids($replication->getBinLogCurrent()->getMariaDbGtid()));
        $checkpoint = $replication->getBinLogCurrent()->getMariaDbGtid();

        $this->insertInDomain(1, 'third');

        $resumed = $this->connectAndRecord($this->newConfigBuilder()->withMariaDbGtid($checkpoint));

        self::assertSame('third', $this->consumeUntilWriteRows($resumed)->values[0]['data']);
    }

    private function insertInDomain(int $domain, string $data): void
    {
        $this->connection->executeStatement('SET SESSION gtid_domain_id = ' . $domain);
        $this->connection->executeStatement('INSERT INTO test (data) VALUES(\'' . $data . '\')');
    }

    /**
     * @return list<string>
     */
    private function sortedGtids(string $position): array
    {
        $gtids = explode(',', $position);
        sort($gtids);

        return $gtids;
    }

    /**
     * @return array{MySQLReplicationFactory, object{events: list<EventDTO>}}
     */
    private function connectAndRecord(ConfigBuilder $configBuilder): array
    {
        $recorder = new class () extends EventSubscribers {
            /** @var list<EventDTO> */
            public array $events = [];

            public function allEvents(EventDTO $event): void
            {
                $this->events[] = $event;
            }
        };

        // heartbeats keep consume() returning, so a missing event fails the test instead of blocking it
        $factory = new MySQLReplicationFactory($configBuilder->withHeartbeatPeriod(1)->build());
        $factory->registerSubscriber($recorder);

        return [$factory, $recorder];
    }

    private function consumeUntilWriteRows(array $replication): WriteRowsDTO
    {
        [$factory, $recorder] = $replication;
        for ($i = 0; $i < 20; ++$i) {
            $factory->consume();
            foreach ($recorder->events as $event) {
                if ($event instanceof WriteRowsDTO) {
                    return $event;
                }
            }
        }

        throw new RuntimeException('No write rows event received');
    }

    private function consumeUntilCheckpoint(MySQLReplicationFactory $factory, string $position): void
    {
        for ($i = 0; $i < 100 && $factory->getBinLogCurrent()->getBinLogPosition() !== $position; ++$i) {
            $factory->consume();
        }

        self::assertSame($position, $factory->getBinLogCurrent()->getBinLogPosition());
    }
}
