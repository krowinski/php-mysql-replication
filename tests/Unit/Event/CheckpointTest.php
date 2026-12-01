<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Event;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinLog\BinLogAuthPluginMode;
use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\BinLog\BinLogSocketConnect;
use MySQLReplication\Config\Config;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\Event;
use MySQLReplication\Event\RowEvent\RowEventFactory;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The checkpoint (file, position, executed GTID set) moves only at transaction boundaries.
 * Every event is ignored by the configuration here: ignored events must move it too.
 */
class CheckpointTest extends TestCase
{
    private const SID = '9b1c8d18-2a76-11e5-a26b-000c2976f3f3';

    private BinLogCurrent $current;

    /** @var list<string> */
    private array $packets = [];

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->current = new BinLogCurrent();
        $this->current->setBinFileName('binlog.000001');
        $this->current->setBinLogPosition('100');

        $socket = $this->createStub(BinLogSocketConnect::class);
        $socket->method('getResponse')->willReturnCallback(fn (): string => (string)array_shift($this->packets));
        $socket->method('getBinLogCurrent')->willReturn($this->current);
        $socket->method('getCheckSum')->willReturn(false);

        $config = $this->createStub(Config::class);
        $config->method('checkEvent')->willReturn(false);

        $this->event = new Event(
            $socket,
            $this->createStub(RowEventFactory::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(CacheInterface::class),
            $config,
            new BinLogServerInfo(10, '8.0.40', 1, 'salt', 33, BinLogAuthPluginMode::CachingSha2Password, 'MySQL', 8.0)
        );
    }

    public function testShouldNotMoveInsideATransaction(): void
    {
        $this->gtid(6, 200);
        $this->query('BEGIN', 300);
        $this->consumeEvent(ConstEventType::TABLE_MAP_EVENT->value + 100, '', 400);
        $this->query('SAVEPOINT `a`', 500);
        $this->query('ROLLBACK TO `a`', 600);
        $this->query('RELEASE SAVEPOINT `a`', 700);

        self::assertSame('100', $this->current->getBinLogPosition());
    }

    public function testShouldMoveOnXid(): void
    {
        $this->query('BEGIN', 300);
        $this->xid(400);

        self::assertSame('400', $this->current->getBinLogPosition());
    }

    public function testShouldMoveOnCommitAndRollbackQueries(): void
    {
        $this->query('BEGIN', 300);
        $this->query('COMMIT', 400);
        self::assertSame('400', $this->current->getBinLogPosition());

        $this->query('BEGIN', 500);
        $this->query('ROLLBACK', 600);
        self::assertSame('600', $this->current->getBinLogPosition());
    }

    public function testShouldMoveOnDdl(): void
    {
        $this->query('CREATE TABLE test (id INT)', 300);

        self::assertSame('300', $this->current->getBinLogPosition());
    }

    public function testShouldTreatAtomicCreateTableSelectAsATransaction(): void
    {
        $this->query('CREATE TABLE `t` (`id` int NOT NULL) START TRANSACTION', 300);
        self::assertSame('100', $this->current->getBinLogPosition());

        $this->xid(400);
        self::assertSame('400', $this->current->getBinLogPosition());
    }

    public function testShouldMoveOnXaPrepare(): void
    {
        $this->query("XA START X'31',X'',1", 300);
        $this->query("XA END X'31',X'',1", 400);
        self::assertSame('100', $this->current->getBinLogPosition());

        $this->consumeEvent(ConstEventType::XA_PREPARE_LOG_EVENT->value, '', 500);
        self::assertSame('500', $this->current->getBinLogPosition());
    }

    public function testShouldFollowRotate(): void
    {
        $this->consumeEvent(
            ConstEventType::ROTATE_EVENT->value,
            BinaryDataReader::pack64bit(4) . 'binlog.000002',
            0
        );

        self::assertSame('binlog.000002', $this->current->getBinFileName());
        self::assertSame('4', $this->current->getBinLogPosition());
    }

    public function testShouldAddAGtidToTheExecutedSetOnlyWhenItsTransactionEnds(): void
    {
        $this->current->setGtid(self::SID . ':1-5');

        $this->gtid(6, 200);
        $this->query('BEGIN', 300);
        self::assertSame(self::SID . ':1-5', $this->current->getGtid());

        $this->xid(400);
        self::assertSame(self::SID . ':1-6', $this->current->getGtid());

        $this->gtid(9, 500);
        $this->query('DROP TABLE test', 600);
        self::assertSame(self::SID . ':1-6:9', $this->current->getGtid());
    }

    public function testShouldKeepTheExecutedSetUnknownWhenItWasNotKnownAtStart(): void
    {
        $this->gtid(6, 200);
        $this->query('BEGIN', 300);
        $this->xid(400);

        self::assertSame('', $this->current->getGtid());
    }

    public function testShouldMoveTheMariaDbGtidOnlyWhenItsTransactionEnds(): void
    {
        $this->current->setMariaDbGtid('0-1-6');

        $this->mariaDbGtid(0, 7, 0, 200);
        self::assertSame('0-1-6', $this->current->getMariaDbGtid());
        self::assertSame('100', $this->current->getBinLogPosition());

        $this->xid(300);
        self::assertSame('0-1-7', $this->current->getMariaDbGtid());

        // FL_STANDALONE: the following statement is a whole event group
        $this->mariaDbGtid(0, 8, 1, 400);
        $this->query('CREATE TABLE test (id INT)', 500);
        self::assertSame('0-1-8', $this->current->getMariaDbGtid());
    }

    public function testShouldKeepOneMariaDbGtidPerDomain(): void
    {
        $this->current->setMariaDbGtid('0-1-6');

        $this->mariaDbGtid(5, 1, 0, 200);
        $this->xid(300);
        self::assertSame('0-1-6,5-1-1', $this->current->getMariaDbGtid());

        $this->mariaDbGtid(0, 7, 0, 400);
        $this->xid(500);
        self::assertSame('0-1-7,5-1-1', $this->current->getMariaDbGtid());
    }

    public function testShouldKeepTheMariaDbGtidUnknownWhenItWasNotKnownAtStart(): void
    {
        $this->mariaDbGtid(0, 7, 0, 200);
        $this->xid(300);

        self::assertSame('', $this->current->getMariaDbGtid());
        self::assertSame('300', $this->current->getBinLogPosition());
    }

    public function testShouldEndATransactionOnXaCommitAndXaRollback(): void
    {
        $this->mariaDbGtid(0, 7, 0, 200);
        $this->query("XA COMMIT X'31',X'',1", 300);
        self::assertSame('300', $this->current->getBinLogPosition());

        $this->mariaDbGtid(0, 8, 0, 400);
        $this->query("XA ROLLBACK X'31',X'',1", 500);
        self::assertSame('500', $this->current->getBinLogPosition());
    }

    private function gtid(int $number, int $position): void
    {
        $this->consumeEvent(
            ConstEventType::GTID_LOG_EVENT->value,
            chr(1) . pack('H*', str_replace('-', '', self::SID)) . BinaryDataReader::pack64bit($number),
            $position
        );
    }

    private function mariaDbGtid(int $domain, int $sequence, int $flags, int $position): void
    {
        $this->consumeEvent(
            ConstEventType::MARIA_GTID_EVENT->value,
            BinaryDataReader::pack64bit($sequence) . pack('V', $domain) . chr($flags),
            $position
        );
    }

    private function query(string $query, int $position): void
    {
        $this->consumeEvent(
            ConstEventType::QUERY_EVENT->value,
            pack('VVCvv', 1, 0, 0, 0, 0) . chr(0) . $query,
            $position
        );
    }

    private function xid(int $position): void
    {
        $this->consumeEvent(ConstEventType::XID_EVENT->value, BinaryDataReader::pack64bit(1), $position);
    }

    private function consumeEvent(int $type, string $body, int $position): void
    {
        // OK byte, then the header: timestamp, type, server id, size, next position, flags
        $this->packets[] = chr(0)
            . pack('V', 0) . chr($type) . pack('V', 1) . pack('V', 19 + strlen($body)) . pack('V', $position) . pack('v', 0)
            . $body;

        $this->event->consume();
    }
}
