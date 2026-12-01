<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Event\RowEvent;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Event\EventInfo;
use MySQLReplication\Event\RowEvent\ColumnDTO;
use MySQLReplication\Event\RowEvent\ColumnDTOCollection;
use MySQLReplication\Event\RowEvent\RowEvent;
use MySQLReplication\Event\RowEvent\TableMap;
use MySQLReplication\Event\RowEvent\TableMapCache;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\Repository\FieldDTO;
use MySQLReplication\Repository\RepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;

class UnreadableValueTest extends TestCase
{
    public function testShouldRejectAColumnTypeItDoesNotKnow(): void
    {
        $this->expectException(MySQLReplicationException::class);
        $this->expectExceptionMessage('Unknown row type: 999');

        $this->makeRowEvent(999, 'x')->makeWriteRowsDTO();
    }

    public function testShouldReturnNullWithAWarningForADateThatCannotBeParsed(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('warning');

        // the old DATETIME format: a number read as YYYYMMDDhhmmss, here not a date at all
        $event = $this->makeRowEvent(ConstFieldType::DATETIME, BinaryDataReader::pack64bit(999), $logger)->makeWriteRowsDTO();

        self::assertNull($event?->values[0]['value']);
    }

    private function makeRowEvent(int $columnType, string $value, ?LoggerInterface $logger = null): RowEvent
    {
        $column = new ColumnDTO(
            new FieldDTO('value', null, null, '', 'x', ''),
            $columnType,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0
        );
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('has')->willReturn(true);
        $cache->method('get')->willReturn(new TableMap('db', 'table', '1', 1, new ColumnDTOCollection([$column])));

        // table id, flags, column count, columns-present bitmap, null bitmap, value
        $body = pack('V', 1) . "\x00\x00" . "\x00\x00" . chr(1) . chr(1) . chr(0) . $value;
        $reader = new BinaryDataReader(str_repeat("\x00", 20) . $body);
        $reader->read(20);

        return new RowEvent(
            $this->createStub(RepositoryInterface::class),
            $reader,
            new EventInfo(0, ConstEventType::WRITE_ROWS_EVENT_V1->value, 1, 19 + strlen($body), '0', 0, false, new BinLogCurrent()),
            new TableMapCache($cache),
            (new ConfigBuilder())->build(),
            $this->createStub(BinLogServerInfo::class),
            $logger ?? new NullLogger()
        );
    }
}
