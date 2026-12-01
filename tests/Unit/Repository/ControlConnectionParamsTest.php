<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Repository;

use Doctrine\DBAL\Connection;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinLog\BinLogException;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\Repository\ControlConnectionParams;
use MySQLReplication\Repository\MySQLRepository;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class ControlConnectionParamsTest extends TestCase
{
    #[RequiresPhpExtension('pdo_mysql')]
    public function testShouldPassTheCertificateAuthorityAndClientCertificate(): void
    {
        $params = ControlConnectionParams::from(
            (new ConfigBuilder())->withHost('db')->withSsl()->withSslCa('/ca.pem')
                ->withSslClientCertificate('/cert.pem', '/key.pem')->build()
        );

        $options = array_values($params['driverOptions']);
        self::assertContains('/ca.pem', $options);
        self::assertContains('/cert.pem', $options);
        self::assertContains('/key.pem', $options);
        self::assertSame('db', $params['host']);
    }

    public function testShouldFailWhenTheServerReportsNoBinaryLog(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);

        $this->expectException(BinLogException::class);
        $this->expectExceptionCode(MySQLReplicationException::BINLOG_NOT_ENABLED_CODE);

        (new MySQLRepository($connection))->getMasterStatus();
    }

    public function testShouldRecogniseTheServerFlavourAndSmallParsingCases(): void
    {
        $greeting = chr(10) . "8.0.36-28-Percona\x00" . pack('V', 1) . str_repeat('a', 8) . "\x00" . pack('v', 0) . chr(33)
            . pack('v', 2) . pack('v', 0) . chr(21) . str_repeat("\x00", 10) . str_repeat('b', 12) . "\x00"
            . "mysql_native_password\x00";
        self::assertTrue(BinLogServerInfo::make($greeting, '8.0.36-28-Percona')->isPercona());

        // no terminating zero byte
        self::assertSame('', BinaryDataReader::decodeNullLength('abc'));
        // an 8 byte integer that fits in 32 bits
        self::assertSame(5, (new BinaryDataReader("\xfe" . BinaryDataReader::pack64bit(5)))->readCodedBinary());
    }
}
