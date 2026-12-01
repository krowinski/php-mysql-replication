<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Event;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinLog\BinLogAuthPluginMode;
use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\BinLog\BinLogSocketConnect;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\Event;
use MySQLReplication\Event\RowEvent\RowEventFactory;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class StreamEdgeCaseTest extends TestCase
{
    private BinLogCurrent $current;

    public function testShouldIgnoreTheEndOfFilePacket(): void
    {
        $this->consume(chr(254) . str_repeat("\x00", 24), dispatched: 0);
    }

    public function testShouldReadAnEventWithoutASemiSyncMarker(): void
    {
        $this->consume($this->packet(ConstEventType::XID_EVENT, BinaryDataReader::pack64bit(1)), semiSync: true);

        self::assertSame('200', $this->current->getBinLogPosition());
    }

    public function testShouldDropTheDummyQueryOfMariaDb(): void
    {
        $this->consume(
            $this->packet(ConstEventType::QUERY_EVENT, pack('VVCvv', 1, 0, 0, 0, 0) . "\x00# Dummy event"),
            mariaDb: true,
            dispatched: 0
        );

        self::assertSame('', $this->current->getBinLogPosition());
    }

    public function testShouldReadTheRotateOfAnOldMariaDbWhichHasNoChecksumBytes(): void
    {
        $this->consume(
            $this->packet(ConstEventType::ROTATE_EVENT, BinaryDataReader::pack64bit(4) . 'binlog.000002'),
            mariaDb: true,
            revision: 5.5
        );

        self::assertSame('binlog', substr($this->current->getBinFileName(), 0, 6));
        self::assertSame('4', $this->current->getBinLogPosition());
    }

    private function consume(
        string $packet,
        bool $semiSync = false,
        bool $mariaDb = false,
        float $revision = 8.0,
        int $dispatched = 1
    ): void {
        $this->current = new BinLogCurrent();
        $socket = $this->createStub(BinLogSocketConnect::class);
        $socket->method('getResponse')->willReturn($packet);
        $socket->method('getBinLogCurrent')->willReturn($this->current);
        $socket->method('getCheckSum')->willReturn(false);
        $socket->method('getSemiSyncEnabled')->willReturn($semiSync);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::exactly($dispatched))->method('dispatch');

        (new Event(
            $socket,
            $this->createStub(RowEventFactory::class),
            $dispatcher,
            $this->createStub(CacheInterface::class),
            (new ConfigBuilder())->build(),
            new BinLogServerInfo(
                10,
                $mariaDb ? '5.5.0-MariaDB' : '8.0.40',
                1,
                'salt',
                33,
                BinLogAuthPluginMode::MysqlNativePassword,
                $mariaDb ? 'MariaDB' : 'MySQL',
                $revision
            )
        ))->consume();
    }

    private function packet(ConstEventType $type, string $body): string
    {
        return chr(0) . pack('V', 0) . chr($type->value) . pack('V', 1) . pack('V', 19 + strlen($body))
            . pack('V', 200) . pack('v', 0) . $body;
    }
}
