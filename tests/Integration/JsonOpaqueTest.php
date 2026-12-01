<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\Event\DTO\WriteRowsDTO;

class JsonOpaqueTest extends BaseCase
{
    public function testShouldDecodeOpaqueValuesInsideJson(): void
    {
        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb() || $this->checkForVersion(5.7)) {
            self::markTestSkipped('Binary JSON is MySQL 5.7+ only');
        }

        $this->connection->executeStatement('SET SESSION time_zone = \'+00:00\'');

        /** @var WriteRowsDTO $event */
        $event = $this->createAndInsertValue(
            'CREATE TABLE test (j JSON, scalar JSON, binary_value JSON)',
            'INSERT INTO test VALUES (
                JSON_OBJECT(
                    \'decimal\', CAST(\'-12.340\' AS DECIMAL(10,3)),
                    \'small\', CAST(\'0.05\' AS DECIMAL(3,2)),
                    \'large\', CAST(\'123456789012345678.123456789\' AS DECIMAL(30,9)),
                    \'date\', CAST(\'2026-01-02\' AS DATE),
                    \'time\', CAST(\'-23:59:59\' AS TIME),
                    \'fraction\', CAST(\'03:04:05.000012\' AS TIME(6)),
                    \'datetime\', CAST(\'2026-01-02 03:04:05.123456\' AS DATETIME(6)),
                    \'timestamp\', TIMESTAMP(\'2026-01-02 03:04:05\')
                ),
                CAST(CAST(\'7.5\' AS DECIMAL(2,1)) AS JSON),
                JSON_ARRAY(x\'FF00\', 1, CAST(\'100:00:00\' AS TIME), CAST(\'-838:59:59\' AS TIME))
            )'
        );

        self::assertEquals(
            [
                'decimal' => '-12.340',
                'small' => '0.05',
                'large' => '123456789012345678.123456789',
                'date' => '2026-01-02',
                'time' => '-23:59:59.000000',
                'fraction' => '03:04:05.000012',
                'datetime' => '2026-01-02 03:04:05.123456',
                'timestamp' => '2026-01-02 03:04:05.000000',
            ],
            json_decode($event->values[0]['j'], true, flags: JSON_THROW_ON_ERROR)
        );
        self::assertSame('7.5', json_decode($event->values[0]['scalar'], flags: JSON_THROW_ON_ERROR));

        // binary has no JSON form, and MySQL itself mangles TIME values over a day when it puts them into JSON:
        // both must come out the way the server shows the stored document
        self::assertSame(
            json_decode((string)$this->connection->fetchOne('SELECT binary_value FROM test'), true),
            json_decode($event->values[0]['binary_value'], true)
        );
    }
}
