<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use MySQLReplication\BinLog\BinLogException;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\UpdateRowsDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\MySQLReplicationFactory;
use MySQLReplication\Repository\MySQLRepository;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

class ServerSettingsTest extends BaseCase
{
    /** @var list<string> statements that put changed global settings back */
    private array $restore = [];

    protected function tearDown(): void
    {
        foreach ($this->restore as $statement) {
            $this->connection->executeStatement($statement);
        }
        $this->restore = [];

        parent::tearDown();
    }

    public function testShouldRefuseAServerThatDoesNotLogRows(): void
    {
        $this->setGlobal('binlog_format', 'STATEMENT');

        $this->expectException(BinLogException::class);
        $this->expectExceptionCode(MySQLReplicationException::BINLOG_FORMAT_NOT_ROW_CODE);

        new MySQLReplicationFactory($this->newConfigBuilder()->build());
    }

    public function testShouldWarnAboutAMinimalRowImageAndReturnMissingColumnsAsNull(): void
    {
        $this->setGlobal('binlog_row_image', 'MINIMAL');
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string)$message;
                }
            }
        };
        $this->connection->executeStatement('CREATE TABLE test (id INT PRIMARY KEY, kept VARCHAR (10), changed VARCHAR (10))');
        $this->connection->executeStatement('INSERT INTO test VALUES (1, \'same\', \'old\')');
        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()->withHeartbeatPeriod(1)->build(),
            logger: $logger
        );
        $recorder = $this->record($factory);

        // a new session, so it picks the global row image up
        $writer = DriverManager::getConnection($this->connection->getParams());
        $writer->executeStatement('UPDATE ' . $this->database . '.test SET changed = \'new\'');
        $update = $this->consumeUntil($factory, $recorder, UpdateRowsDTO::class);

        self::assertStringContainsString('binlog_row_image', $logger->warnings[0]);
        self::assertSame(['id' => 1, 'kept' => null, 'changed' => null], $update->values[0]['before']);
        self::assertSame(['id' => null, 'kept' => null, 'changed' => 'new'], $update->values[0]['after']);
    }

    public function testShouldReportAnErrorTheServerSendsInsteadOfTheStream(): void
    {
        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()->withBinLogFileName('no-such-binlog.000001')->withBinLogPosition('4')->build()
        );

        $this->expectException(BinLogException::class);
        $this->expectExceptionMessage('binary log');

        $factory->consume();
    }

    public function testShouldRunUntilToldToStop(): void
    {
        $factory = new MySQLReplicationFactory($this->newConfigBuilder()->withHeartbeatPeriod(1)->build());
        $recorder = $this->record($factory);
        $this->connection->executeStatement('CREATE TABLE test (id INT)');
        $this->connection->executeStatement('INSERT INTO test VALUES (1)');

        $factory->runWithStopCheck(static fn (): bool => $recorder->find(WriteRowsDTO::class) !== null);

        self::assertNotNull($recorder->find(WriteRowsDTO::class));
    }

    public function testShouldRunUntilASubscriberThrows(): void
    {
        $factory = new MySQLReplicationFactory($this->newConfigBuilder()->build());
        $factory->registerSubscriber(new class () extends EventSubscribers {
            public function onWrite(WriteRowsDTO $event): void
            {
                throw new RuntimeException('stop here');
            }
        });
        $this->connection->executeStatement('CREATE TABLE test (id INT)');
        $this->connection->executeStatement('INSERT INTO test VALUES (1)');

        $this->expectExceptionMessage('stop here');

        $factory->run();
    }

    public function testShouldNoticeThatTheServerClosedTheControlConnection(): void
    {
        $control = DriverManager::getConnection($this->connection->getParams());
        $repository = new MySQLRepository($control);
        $id = (int)$control->fetchOne('SELECT CONNECTION_ID()');
        self::assertTrue($repository->ping($control));

        $this->connection->executeStatement('KILL ' . $id);

        self::assertFalse($repository->ping($control));
    }

    public function testShouldKeepStreamingAfterTheServerDroppedTheControlConnection(): void
    {
        // without binlog metadata every new table is looked up over the control connection
        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()->withUseTableMapMetadata(false)->withHeartbeatPeriod(1)->build()
        );
        $this->connection->executeStatement('CREATE TABLE test (id INT)');
        $id = (int)$factory->getDbConnection()?->fetchOne('SELECT CONNECTION_ID()');
        $this->connection->executeStatement('KILL ' . $id);

        $this->connection->executeStatement('INSERT INTO test VALUES (5)');

        self::assertSame(5, $this->consumeFirstWrite($factory)?->values[0]['id']);
        self::assertNotSame($id, (int)$factory->getDbConnection()?->fetchOne('SELECT CONNECTION_ID()'));
    }

    public function testShouldKeepDecodingWhenTheTableMapCacheIsFull(): void
    {
        foreach (range(1, 6) as $number) {
            $this->connection->executeStatement('CREATE TABLE cached' . $number . ' (id INT)');
        }
        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()->withTableCacheSize(2)->withHeartbeatPeriod(1)->withCustom(['any' => 'value'])
                ->withCharset('utf8mb4')->build()
        );
        $recorder = $this->record($factory);

        foreach (range(1, 6) as $number) {
            $this->connection->executeStatement('INSERT INTO cached' . $number . ' VALUES (' . $number . ')');
        }
        for ($i = 0; $i < 60 && count($recorder->all(WriteRowsDTO::class)) < 6; ++$i) {
            $factory->consume();
        }

        $rows = $recorder->all(WriteRowsDTO::class);
        self::assertSame(range(1, 6), array_map(static fn (WriteRowsDTO $row): int => $row->values[0]['id'], $rows));
        // events and their parts can be serialized, e.g. to put them on a queue
        self::assertJson((string)json_encode($rows[0], JSON_THROW_ON_ERROR));
    }

    private function setGlobal(string $name, string $value): void
    {
        $previous = (string)$this->connection->fetchOne('SELECT @@GLOBAL.' . $name);
        $this->restore[] = 'SET GLOBAL ' . $name . ' = \'' . $previous . '\'';
        $this->connection->executeStatement('SET GLOBAL ' . $name . ' = \'' . $value . '\'');
    }

    private function record(MySQLReplicationFactory $factory): object
    {
        $recorder = new class () extends EventSubscribers {
            /** @var list<EventDTO> */
            public array $events = [];

            public function allEvents(EventDTO $event): void
            {
                $this->events[] = $event;
            }

            public function find(string $class): ?EventDTO
            {
                return $this->all($class)[0] ?? null;
            }

            public function all(string $class): array
            {
                return array_values(array_filter($this->events, static fn (EventDTO $event): bool => $event instanceof $class));
            }
        };
        $factory->registerSubscriber($recorder);

        return $recorder;
    }

    private function consumeUntil(MySQLReplicationFactory $factory, object $recorder, string $class): EventDTO
    {
        for ($i = 0; $i < 20 && $recorder->find($class) === null; ++$i) {
            $factory->consume();
        }

        return $recorder->find($class) ?? throw new RuntimeException('No ' . $class . ' received');
    }
}
