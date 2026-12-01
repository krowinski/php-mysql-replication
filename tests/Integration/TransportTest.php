<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\MySQLReplicationFactory;
use MySQLReplication\Repository\MySQLRepository;

class TransportTest extends BaseCase
{
    private const USER = 'socket_test_user';

    /** @var resource|null */
    private $proxy;

    protected function tearDown(): void
    {
        if (is_resource($this->proxy)) {
            proc_terminate($this->proxy);
            proc_close($this->proxy);
        }
        $this->connection->executeStatement('DROP USER IF EXISTS ' . self::USER);

        parent::tearDown();
    }

    public function testShouldStreamThroughAUnixSocket(): void
    {
        $path = (string)getenv('DB_SOCKET');
        if ($path === '' || !file_exists($path) || $this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()
            || getenv('DB_HOST') !== 'replication-test-mysql' || $this->checkForVersion(8.0)) {
            self::markTestSkipped('Needs the MySQL socket shared by docker-compose.yml');
        }

        // not in the server auth cache: full authentication, which a Unix socket permits without TLS
        $this->connection->executeStatement('DROP USER IF EXISTS ' . self::USER);
        $this->connection->executeStatement(
            'CREATE USER ' . self::USER . ' IDENTIFIED WITH caching_sha2_password BY \'secret-password\''
        );
        $this->connection->executeStatement('GRANT SELECT, REPLICATION SLAVE, REPLICATION CLIENT ON *.* TO ' . self::USER);
        $this->connection->executeStatement('FLUSH PRIVILEGES');

        // without its own control connection, which would put the account into the authentication cache first
        $this->assertStreams(
            (new ConfigBuilder())->withUser(self::USER)->withPassword('secret-password')->withHost('unix://' . $path),
            // a connection of its own: the repository closes it when the factory is destroyed
            new MySQLRepository(DriverManager::getConnection($this->connection->getParams()))
        );
        $this->connection->executeStatement('FLUSH PRIVILEGES');
        // and with it, over the socket
        $this->assertStreams(
            (new ConfigBuilder())->withUser(self::USER)->withPassword('secret-password')->withHost('unix://' . $path)->withSlaveId(667)
                ->withSlaveUuid('0015d2b6-8a06-4e5e-8c07-206ef3fbd667')
        );
    }

    public function testShouldStreamOverIpv6(): void
    {
        // a forwarder on [::1] stands in for a server reachable only over IPv6
        $target = (getenv('DB_HOST') ?: '127.0.0.1') . ':' . (getenv('DB_PORT') ?: 3306);
        $this->proxy = proc_open([PHP_BINARY, __DIR__ . '/ipv6-forwarder.php', $target], [1 => ['pipe', 'w']], $pipes);
        $port = (int)fgets($pipes[1]);
        if ($port === 0) {
            self::markTestSkipped('No IPv6 loopback');
        }

        $this->assertStreams(
            (new ConfigBuilder())
                ->withUser(getenv('DB_USER') ?: 'root')
                ->withPassword(getenv('DB_PASSWORD') ?: 'root')
                ->withHost('::1')
                ->withPort($port)
        );
    }

    private function assertStreams(ConfigBuilder $configBuilder, ?MySQLRepository $repository = null): void
    {
        $factory = new MySQLReplicationFactory($configBuilder->withHeartbeatPeriod(1)->build(), $repository);

        $this->connection->executeStatement('USE ' . $this->database);
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS test (data VARCHAR (50))');
        $this->connection->executeStatement('INSERT INTO test VALUES (\'transported\')');
        self::assertSame('transported', $this->consumeFirstWrite($factory)?->values[0]['data']);
        // close the control connection before the transport is torn down
        $factory->getDbConnection()?->close();
    }
}
