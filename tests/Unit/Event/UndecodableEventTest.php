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
use MySQLReplication\Event\TransactionPayloadDecoder;
use MySQLReplication\Event\UndecodableEventException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class UndecodableEventTest extends TestCase
{
    private const POSITION = 200;

    private BinLogCurrent $current;

    public static function undecodableTypes(): array
    {
        return [
            'transaction payload' => [ConstEventType::TRANSACTION_PAYLOAD_EVENT],
            'MariaDB compressed query' => [ConstEventType::MARIA_QUERY_COMPRESSED_EVENT],
            'MariaDB compressed write v1' => [ConstEventType::MARIA_WRITE_ROWS_COMPRESSED_EVENT_V1],
            'MariaDB compressed update v1' => [ConstEventType::MARIA_UPDATE_ROWS_COMPRESSED_EVENT_V1],
            'MariaDB compressed delete v1' => [ConstEventType::MARIA_DELETE_ROWS_COMPRESSED_EVENT_V1],
            'MariaDB compressed write' => [ConstEventType::MARIA_WRITE_ROWS_COMPRESSED_EVENT],
            'MariaDB compressed update' => [ConstEventType::MARIA_UPDATE_ROWS_COMPRESSED_EVENT],
            'MariaDB compressed delete' => [ConstEventType::MARIA_DELETE_ROWS_COMPRESSED_EVENT],
        ];
    }

    #[DataProvider('undecodableTypes')]
    public function testShouldStopTheStreamByDefault(ConstEventType $type): void
    {
        $event = $this->makeEvent($type, new ConfigBuilder());

        try {
            $event->consume();
            self::fail('No exception thrown');
        } catch (UndecodableEventException $exception) {
            self::assertStringContainsString($type->name, $exception->getMessage());
            // a restart must meet the event again
            self::assertSame('100', $this->current->getBinLogPosition());
        }
    }

    public function testShouldSkipWithAWarningWhenAskedTo(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $this->makeEvent(
            ConstEventType::TRANSACTION_PAYLOAD_EVENT,
            (new ConfigBuilder())->withSkipUndecodableEvents(),
            $logger
        )->consume();

        // the payload is a whole transaction, skipping it moves the checkpoint
        self::assertSame((string)self::POSITION, $this->current->getBinLogPosition());
    }

    public function testShouldNotStopOnAnIgnoredEvent(): void
    {
        $this->makeEvent(
            ConstEventType::TRANSACTION_PAYLOAD_EVENT,
            (new ConfigBuilder())->withEventsIgnore([ConstEventType::TRANSACTION_PAYLOAD_EVENT->value])
        )->consume();

        self::assertSame((string)self::POSITION, $this->current->getBinLogPosition());
    }

    public function testShouldNotStopWhenTheRowsItCarriesAreNotWanted(): void
    {
        $this->makeEvent(
            ConstEventType::MARIA_UPDATE_ROWS_COMPRESSED_EVENT,
            (new ConfigBuilder())->withEventsOnly([ConstEventType::WRITE_ROWS_EVENT_V2->value])
        )->consume();

        $this->addToAssertionCount(1);
    }

    private function makeEvent(ConstEventType $type, ConfigBuilder $configBuilder, ?LoggerInterface $logger = null): Event
    {
        $this->current = new BinLogCurrent();
        $this->current->setBinFileName('binlog.000001');
        $this->current->setBinLogPosition('100');

        $body = BinaryDataReader::pack64bit(1);
        $socket = $this->createStub(BinLogSocketConnect::class);
        $socket->method('getResponse')->willReturn(
            chr(0) . pack('V', 0) . chr($type->value) . pack('V', 1) . pack('V', 19 + strlen($body))
            . pack('V', self::POSITION) . pack('v', 0) . $body
        );
        $socket->method('getBinLogCurrent')->willReturn($this->current);
        $socket->method('getCheckSum')->willReturn(false);

        // as on a machine without ext-zstd
        $decoder = $this->createStub(TransactionPayloadDecoder::class);
        $decoder->method('isSupported')->willReturn(false);

        return new Event(
            $socket,
            $this->createStub(RowEventFactory::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(CacheInterface::class),
            $configBuilder->build(),
            new BinLogServerInfo(10, '8.0.40', 1, 'salt', 33, BinLogAuthPluginMode::CachingSha2Password, 'MySQL', 8.0),
            $logger ?? new NullLogger(),
            $decoder
        );
    }
}
