<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\BinLog\BinLogException;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\MySQLReplicationFactory;
use MySQLReplication\Repository\MySQLRepository;
use MySQLReplication\Socket\SocketException;

class TlsTest extends BaseCase
{
    private const USER = 'tls_test_user';

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb() || $this->checkForVersion(8.0)) {
            self::markTestSkipped('MySQL 8.0+ only: caching_sha2_password and a server certificate out of the box');
        }

        $this->connection->executeStatement('DROP USER IF EXISTS ' . self::USER);
        $this->connection->executeStatement(
            'CREATE USER ' . self::USER . ' IDENTIFIED WITH caching_sha2_password BY \'secret-password\' REQUIRE SSL'
        );
        $this->connection->executeStatement('GRANT SELECT, REPLICATION SLAVE, REPLICATION CLIENT ON *.* TO ' . self::USER);
        // empties the password cache, so the server asks for full authentication
        $this->connection->executeStatement('FLUSH PRIVILEGES');
    }

    protected function tearDown(): void
    {
        if (!$this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            $this->connection->executeStatement('DROP USER IF EXISTS ' . self::USER);
        }

        parent::tearDown();
    }

    public function testShouldAuthenticateInFullAndStreamOverTls(): void
    {
        // first the replication stream alone: with its own control connection the account would already be in the
        // server's authentication cache and no password would be sent
        $factory = new MySQLReplicationFactory(
            $this->tlsConfig()->withSslVerify(false)->build(),
            new MySQLRepository($this->connection)
        );

        // the control connection is encrypted as well
        $control = new MySQLReplicationFactory($this->tlsConfig()->withSslVerify(false)->withSlaveId(667)
            ->withSlaveUuid('0015d2b6-8a06-4e5e-8c07-206ef3fbd667')->build());
        $cipher = $control->getDbConnection()?->fetchAssociative('SHOW SESSION STATUS LIKE \'Ssl_cipher\'');
        self::assertNotEmpty($cipher['Value'] ?? '');

        $this->connection->executeStatement('CREATE TABLE test (data VARCHAR (50))');
        $this->connection->executeStatement('INSERT INTO test VALUES (\'over tls\')');
        self::assertSame('over tls', $this->consumeFirstWrite($factory)?->values[0]['data']);
    }

    public function testShouldRefuseACertificateThatDoesNotMatchByDefault(): void
    {
        // the certificate MySQL generates for itself is signed by an unknown CA
        $this->expectException(SocketException::class);
        $this->expectExceptionCode(SocketException::SOCKET_TLS_FAILED_CODE);

        new MySQLReplicationFactory($this->tlsConfig()->build(), new MySQLRepository($this->connection));
    }

    public function testShouldNotSendThePasswordWithoutTls(): void
    {
        $this->connection->executeStatement('ALTER USER ' . self::USER . ' REQUIRE NONE');
        $this->connection->executeStatement('FLUSH PRIVILEGES');

        $this->expectException(BinLogException::class);
        $this->expectExceptionMessage('full authentication');

        new MySQLReplicationFactory($this->tlsConfig()->withSsl(false)->build(), new MySQLRepository($this->connection));
    }

    private function tlsConfig(): ConfigBuilder
    {
        return (new ConfigBuilder())
            ->withUser(self::USER)
            ->withPassword('secret-password')
            ->withHost(getenv('DB_HOST') ?: '127.0.0.1')
            ->withPort((int)(getenv('DB_PORT') ?: 3306))
            ->withHeartbeatPeriod(1)
            ->withSsl();
    }
}
