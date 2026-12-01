<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\BinLog\BinLogException;
use MySQLReplication\MySQLReplicationFactory;
use MySQLReplication\Repository\MySQLRepository;
use MySQLReplication\Socket\Socket;
use MySQLReplication\Socket\SocketInterface;

class AuthenticationTest extends BaseCase
{
    private const USER = 'native_test_user';

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP USER IF EXISTS ' . self::USER);

        parent::tearDown();
    }

    public function testShouldSwitchToTheAuthenticationPluginOfTheAccount(): void
    {
        $serverInfo = $this->mySQLReplicationFactory?->getServerInfo();
        if ($serverInfo?->isMariaDb() || $this->checkForVersion(8.0)
            || version_compare((string)$serverInfo?->serverVersion, '8.4', '>=')) {
            self::markTestSkipped('MySQL 8.0: caching_sha2_password by default, mysql_native_password still available');
        }
        // the server offers caching_sha2_password first and then asks for the account's own plugin
        $this->connection->executeStatement('DROP USER IF EXISTS ' . self::USER);
        $this->connection->executeStatement(
            'CREATE USER ' . self::USER . ' IDENTIFIED WITH mysql_native_password BY \'secret-password\''
        );
        $this->connection->executeStatement('GRANT SELECT, REPLICATION SLAVE, REPLICATION CLIENT ON *.* TO ' . self::USER);

        $factory = new MySQLReplicationFactory(
            $this->newConfigBuilder()->withUser(self::USER)->withPassword('secret-password')->withHeartbeatPeriod(1)->build()
        );
        $this->connection->executeStatement('CREATE TABLE test (id INT)');
        $this->connection->executeStatement('INSERT INTO test VALUES (7)');

        self::assertSame(7, $this->consumeFirstWrite($factory)?->values[0]['id']);
    }

    public function testShouldRefuseSslWithASocketThatCannotDoTls(): void
    {
        $plainSocket = new class () implements SocketInterface {
            private Socket $socket;

            public function __construct()
            {
                $this->socket = new Socket();
            }

            public function connectToStream(string $host, int $port): void
            {
                $this->socket->connectToStream($host, $port);
            }

            public function readFromSocket(int $length): string
            {
                return $this->socket->readFromSocket($length);
            }

            public function writeToSocket(string $data): void
            {
                $this->socket->writeToSocket($data);
            }
        };

        $this->expectException(BinLogException::class);
        $this->expectExceptionMessage('does not support TLS');

        new MySQLReplicationFactory(
            $this->newConfigBuilder()->withSsl()->build(),
            new MySQLRepository($this->connection),
            socket: $plainSocket
        );
    }
}
