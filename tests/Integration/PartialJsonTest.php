<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\DTO\PartialUpdateRowsDTO;
use MySQLReplication\Event\DTO\UpdateRowsDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\Event\RowEvent\JsonDiff;
use MySQLReplication\Event\RowEvent\PartialJsonUpdate;
use MySQLReplication\MySQLReplicationFactory;

class PartialJsonTest extends BaseCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb() || $this->checkForVersion(8.0)) {
            self::markTestSkipped('MySQL 8.0+ only');
        }

        $this->connection->executeStatement('CREATE TABLE test (id INT PRIMARY KEY, a JSON, other JSON, b JSON)');
        $document = 'JSON_OBJECT(\'name\', \'before\', \'count\', 1, \'gone\', true, \'list\', JSON_ARRAY(1, 2),'
            . ' \'padding\', REPEAT(\'x\', 500))';
        $this->connection->executeStatement(
            'INSERT INTO test VALUES (1, ' . $document . ', NULL, ' . $document . '),'
            . ' (2, ' . $document . ', NULL, ' . $document . ')'
        );
        $this->connection->executeStatement('SET SESSION binlog_row_value_options = PARTIAL_JSON');
    }

    public function testShouldDeliverTheEditsOfEveryPartialColumnAndRow(): void
    {
        $this->connection->executeStatement(
            'UPDATE test SET
                a = JSON_REMOVE(JSON_REPLACE(a, \'$.name\', \'after\', \'$.count\', 100000), \'$.gone\'),
                other = JSON_OBJECT(\'full\', 1),
                b = JSON_SET(b, \'$.new\', JSON_OBJECT(\'k\', \'v\'), \'$.list[2]\', 9)'
        );

        $event = $this->skipUntil(UpdateRowsDTO::class);

        self::assertInstanceOf(PartialUpdateRowsDTO::class, $event);
        self::assertSame(2, $event->changedRows);
        foreach ($event->values as $row) {
            self::assertSame('before', json_decode($row['before']['a'], true)['name']);
            self::assertSame(
                [
                    ['REPLACE', '$.name', '"after"'],
                    ['REPLACE', '$.count', '100000'],
                    ['REMOVE', '$.gone', null],
                ],
                $this->describe($row['after']['a'])
            );
            // a column assigned a new document is logged in full
            self::assertSame('{"full":1}', $row['after']['other']);
            self::assertSame(
                [
                    ['INSERT', '$.new', '{"k":"v"}'],
                    ['INSERT', '$.list[2]', '9'],
                ],
                $this->describe($row['after']['b'])
            );
        }
        self::assertSame([1, 2], array_column(array_column($event->values, 'after'), 'id'));
        // serialized, an edit list keeps its operations and paths
        $serialized = json_decode((string)json_encode($event->values[0]['after']['b'], JSON_THROW_ON_ERROR), true);
        self::assertSame('$.new', $serialized[0]['path']);
    }

    public function testShouldDeliverPartialUpdatesToAConsumerOfUpdatesOnly(): void
    {
        $consumer = new class () extends EventSubscribers {
            public ?UpdateRowsDTO $received = null;

            public function onUpdate(UpdateRowsDTO $event): void
            {
                $this->received = $event;
            }
        };
        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()
                ->withEventsOnly([ConstEventType::UPDATE_ROWS_EVENT_V2->value])
                ->withHeartbeatPeriod(1)
                ->build()
        );
        $factory->registerSubscriber($consumer);

        $this->connection->executeStatement('UPDATE test SET a = JSON_SET(a, \'$.name\', \'after\') WHERE id = 1');
        for ($i = 0; $i < 20 && $consumer->received === null; ++$i) {
            $factory->consume();
        }

        self::assertInstanceOf(PartialUpdateRowsDTO::class, $consumer->received);
    }

    public function testShouldPassOverAPartialUpdateOfAFilteredTable(): void
    {
        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()->withTablesIgnore(['test'])->withHeartbeatPeriod(1)->build()
        );
        $this->connection->executeStatement('CREATE TABLE marker (data VARCHAR (10))');

        $this->connection->executeStatement('UPDATE test SET a = JSON_SET(a, \'$.name\', \'after\') WHERE id = 1');
        $this->connection->executeStatement('INSERT INTO marker VALUES (\'marker\')');

        self::assertSame('marker', $this->consumeFirstWrite($factory)?->values[0]['data']);
    }

    /**
     * @return list<array{string, string, string|null}>
     */
    private function describe(mixed $value): array
    {
        self::assertInstanceOf(PartialJsonUpdate::class, $value);

        return array_map(
            static fn (JsonDiff $diff): array => [$diff->operation->name, $diff->path, $diff->value],
            $value->diffs
        );
    }
}
