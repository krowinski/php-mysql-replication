<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use Doctrine\DBAL\Connection;
use MySQLReplication\BinLog\CheckpointTracker;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\FormatDescriptionEventDTO;
use MySQLReplication\Event\DTO\MariaDbGtidLogDTO;
use MySQLReplication\Event\DTO\QueryDTO;
use MySQLReplication\Event\DTO\RotateDTO;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\MySQLReplicationFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class BaseCase extends TestCase
{
    protected ?MySQLReplicationFactory $mySQLReplicationFactory;

    protected Connection $connection;

    protected string $database = 'mysqlreplication_test';

    /**
     * One consume() can deliver several events, e.g. those of a compressed transaction.
     *
     * @var list<EventDTO>
     */
    private array $receivedEvents = [];

    protected ConfigBuilder $configBuilder;

    private TestEventSubscribers $testEventSubscribers;

    private static bool $serverVersionPrinted = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configBuilder = $this->newConfigBuilder()->withEventsIgnore($this->getIgnoredEvents());

        $this->connect();

        self::assertInstanceOf(RotateDTO::class, $this->getEvent());
        self::assertInstanceOf(FormatDescriptionEventDTO::class, $this->getEvent());
        self::assertInstanceOf(QueryDTO::class, $this->getEvent());
        self::assertInstanceOf(QueryDTO::class, $this->getEvent());
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->disconnect();
    }

    public function setEvent(EventDTO $eventDTO): void
    {
        // MariaDB opens a transaction with its GTID event where MySQL sends a BEGIN query. Present both the same
        // way, so one event sequence can be asserted on both servers.
        if ($eventDTO instanceof MariaDbGtidLogDTO) {
            // FL_STANDALONE: nothing is opened
            if (($eventDTO->flag & CheckpointTracker::MARIADB_FL_STANDALONE) !== 0) {
                return;
            }
            $eventDTO = new QueryDTO($eventDTO->getEventInfo(), '', 0, 'BEGIN', 0);
        }

        $this->receivedEvents[] = $eventDTO;
    }

    public function connect(): void
    {
        $this->mySQLReplicationFactory = new MySQLReplicationFactory($this->configBuilder->build());
        $this->testEventSubscribers = new TestEventSubscribers($this);
        $this->mySQLReplicationFactory->registerSubscriber($this->testEventSubscribers);

        $connection = $this->mySQLReplicationFactory->getDbConnection();
        if ($connection === null) {
            throw new RuntimeException('Connection not initialized');
        }
        $this->connection = $connection;

        if (!self::$serverVersionPrinted) {
            $serverInfo = $this->mySQLReplicationFactory->getServerInfo();
            fwrite(STDERR, sprintf(
                "\n>> Tests running against MySQL server version: %s (%s)\n\n",
                $serverInfo->serverVersion,
                $serverInfo->versionName
            ));
            self::$serverVersionPrinted = true;
        }
        $this->connection->executeStatement('SET SESSION time_zone = "UTC"');
        $this->connection->executeStatement('DROP DATABASE IF EXISTS ' . $this->database);
        $this->connection->executeStatement('CREATE DATABASE ' . $this->database);
        $this->connection->executeStatement('USE ' . $this->database);
        $this->connection->executeStatement('SET SESSION sql_mode = \'\';');
    }

    protected function getIgnoredEvents(): array
    {
        return [
            ConstEventType::GTID_LOG_EVENT->value, // Generally in here
            ConstEventType::ROWS_QUERY_LOG_EVENT->value, // Just debugging, there is a special test for it
        ];
    }

    protected function getEvent(): EventDTO
    {
        if ($this->mySQLReplicationFactory === null) {
            throw new RuntimeException('MySQLReplicationFactory not initialized');
        }

        // events can be null lets us continue until we find event
        while ($this->receivedEvents === []) {
            $this->mySQLReplicationFactory->consume();
        }

        return array_shift($this->receivedEvents);
    }

    /**
     * A configuration for the server under test, to be adjusted per test.
     */
    protected function newConfigBuilder(): ConfigBuilder
    {
        return (new ConfigBuilder())
            ->withUser(getenv('DB_USER') ?: 'root')
            ->withHost(getenv('DB_HOST') ?: '0.0.0.0')
            ->withPassword(getenv('DB_PASSWORD') ?: 'root')
            ->withPort((int)(getenv('DB_PORT') ?: 3306));
    }

    /**
     * Reads events of the default connection until one of the given class.
     *
     * @template T of EventDTO
     * @param class-string<T> $class
     * @return T
     */
    protected function skipUntil(string $class): EventDTO
    {
        do {
            $event = $this->getEvent();
        } while (!$event instanceof $class);

        return $event;
    }

    /**
     * Consumes another connection until it delivers inserted rows; null when it does not. Needs a heartbeat, so
     * that consume() returns without them.
     */
    protected function consumeFirstWrite(MySQLReplicationFactory $factory): ?WriteRowsDTO
    {
        $recorder = new class () extends EventSubscribers {
            public ?WriteRowsDTO $received = null;

            public function onWrite(WriteRowsDTO $event): void
            {
                $this->received ??= $event;
            }
        };
        $factory->registerSubscriber($recorder);
        for ($i = 0; $i < 20 && $recorder->received === null; ++$i) {
            $factory->consume();
        }
        $factory->unregisterSubscriber($recorder);

        return $recorder->received;
    }

    protected function disconnect(): void
    {
        if ($this->mySQLReplicationFactory === null) {
            return;
        }
        $this->mySQLReplicationFactory->unregisterSubscriber($this->testEventSubscribers);
        $this->mySQLReplicationFactory = null;
        $this->receivedEvents = [];
    }

    protected function checkForVersion(float $version): bool
    {
        /** @phpstan-ignore-next-line */
        return $this->mySQLReplicationFactory->getServerInfo()
                ->versionRevision < $version;
    }

    protected function createAndInsertValue(string $createQuery, string $insertQuery): EventDTO
    {
        $this->connection->executeStatement($createQuery);
        $this->connection->executeStatement($insertQuery);

        self::assertInstanceOf(QueryDTO::class, $this->getEvent());
        self::assertInstanceOf(QueryDTO::class, $this->getEvent());
        self::assertInstanceOf(TableMapDTO::class, $this->getEvent());

        return $this->getEvent();
    }
}
