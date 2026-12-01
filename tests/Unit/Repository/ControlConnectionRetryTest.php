<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use MySQLReplication\Repository\MySQLRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ControlConnectionRetryTest extends TestCase
{
    private const ROW_FORMAT = ['Value' => 'ROW'];

    public static function lostConnectionErrors(): array
    {
        return [
            'server has gone away' => [new ConnectionLost(self::driverError(2006), null)],
            'disconnected for inactivity' => [new ConnectionLost(self::driverError(4031), null)],
            'lost during the query' => [new DriverException(self::driverError(2013), null)],
        ];
    }

    #[DataProvider('lostConnectionErrors')]
    public function testShouldRepeatAQueryOnceWhenTheConnectionWasLost(DriverException $error): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('close');
        $connection->expects(self::exactly(2))->method('fetchAssociative')->willReturnOnConsecutiveCalls(
            self::throwException($error),
            self::ROW_FORMAT
        );
        $repository = new class ($connection) extends MySQLRepository {
            public function __destruct()
            {
            }
        };

        self::assertTrue($repository->isRowFormat());
    }

    public function testShouldGiveUpWhenTheSecondAttemptFailsToo(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willThrowException(new ConnectionLost(self::driverError(2006), null));

        $this->expectException(ConnectionLost::class);

        (new MySQLRepository($connection))->isRowFormat();
    }

    public function testShouldNotRepeatAQueryThatFailedForAnotherReason(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchAssociative')
            ->willThrowException(new DriverException(self::driverError(1142), null));

        $this->expectException(DriverException::class);

        (new MySQLRepository($connection))->isRowFormat();
    }

    private static function driverError(int $code): AbstractException
    {
        return new class ('error ' . $code, null, $code) extends AbstractException {
        };
    }
}
