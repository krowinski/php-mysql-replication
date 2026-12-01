<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\Event\DTO\WriteRowsDTO;

/**
 * Columns in the pre-5.6 temporal formats, which servers upgraded from old versions still carry. Only MariaDB can
 * create them today.
 */
class LegacyTemporalTest extends BaseCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            self::markTestSkipped('MariaDB only: mysql56_temporal_format');
        }
        $this->connection->executeStatement('SET GLOBAL mysql56_temporal_format = OFF');
    }

    protected function tearDown(): void
    {
        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            $this->connection->executeStatement('SET GLOBAL mysql56_temporal_format = ON');
        }

        parent::tearDown();
    }

    public function testShouldDecodeTheOldDateAndTimeFormats(): void
    {
        /** @var WriteRowsDTO $event */
        $event = $this->createAndInsertValue(
            'CREATE TABLE test (dt DATETIME, ts TIMESTAMP NULL, t TIME, d DATE)',
            'INSERT INTO test VALUES (\'2026-01-02 03:04:05\', \'2026-01-02 03:04:05\', \'12:34:56\', \'2026-01-02\'),
                (\'0000-00-00 00:00:00\', NULL, \'00:00:00\', \'0000-00-00\')'
        );

        self::assertSame(
            ['dt' => '2026-01-02 03:04:05', 'ts' => '2026-01-02 03:04:05', 't' => '12:34:56', 'd' => '2026-01-02'],
            $event->values[0]
        );
        self::assertSame(['dt' => null, 'ts' => null, 't' => '00:00:00', 'd' => null], $event->values[1]);
    }
}
