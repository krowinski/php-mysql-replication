<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\MySQLReplicationFactory;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

class SemiSyncTest extends BaseCase
{
    private ?string $prefix = null;

    protected function setUp(): void
    {
        parent::setUp();

        // MariaDB has semi-sync built in; MySQL needs the plugin, named after "source" since 8.0.26
        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb()) {
            $this->prefix = 'rpl_semi_sync_master';
        } elseif ($this->checkForVersion(8.0)) {
            self::markTestSkipped('MySQL 8.0+ or MariaDB');
        } else {
            $this->prefix = 'rpl_semi_sync_source';
            // stays installed (disabled again after the test): it cannot be removed while a replica is connected
            try {
                $this->connection->executeStatement('INSTALL PLUGIN rpl_semi_sync_source SONAME \'semisync_source.so\'');
            } catch (Throwable) {
                // already installed
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== null) {
            $this->connection->executeStatement('SET GLOBAL ' . $this->prefix . '_enabled = OFF');
        }

        parent::tearDown();
    }

    public function testShouldAcknowledgeEveryTransactionTheServerWaitsFor(): void
    {
        $this->connection->executeStatement('CREATE TABLE test (id INT)');
        $this->connection->executeStatement('SET GLOBAL ' . $this->prefix . '_timeout = 5000');
        $this->connection->executeStatement('SET GLOBAL ' . $this->prefix . '_enabled = ON');
        $factory = new MySQLReplicationFactory($this->newConfigBuilder()->withSemiSync()->withHeartbeatPeriod(1)->build());
        $acknowledged = $this->semiSyncStatus('yes_tx');
        // the first events register the replica with the semi-sync master
        $factory->consume();

        // the INSERT blocks its session until the acknowledgement arrives, so it runs in another process
        // the same connection settings as the test itself: the CI runner defines no DB_* variables
        $insert = sprintf(
            '(new PDO(%s, %s, %s))->exec(%s);',
            var_export('mysql:host=' . (getenv('DB_HOST') ?: '0.0.0.0') . ';port=' . (getenv('DB_PORT') ?: 3306), true),
            var_export(getenv('DB_USER') ?: 'root', true),
            var_export(getenv('DB_PASSWORD') ?: 'root', true),
            var_export('INSERT INTO ' . $this->database . '.test VALUES (1)', true)
        );
        $writer = proc_open([PHP_BINARY, '-r', $insert], [], $pipes);
        self::assertIsResource($writer);
        for ($i = 0; $i < 20 && $this->semiSyncStatus('yes_tx') === $acknowledged; ++$i) {
            $factory->consume();
        }
        self::assertSame(0, proc_close($writer));

        self::assertGreaterThan($acknowledged, $this->semiSyncStatus('yes_tx'));
    }

    public function testShouldFallBackToAsynchronousReplicationWhenTheServerHasSemiSyncOff(): void
    {
        $logger = new class () extends AbstractLogger {
            public string $warnings = '';

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings .= $message;
                }
            }
        };

        new MySQLReplicationFactory($this->newConfigBuilder()->withSemiSync()->build(), logger: $logger);

        self::assertStringContainsString('falling back to asynchronous replication', $logger->warnings);
    }

    private function semiSyncStatus(string $name): int
    {
        $variable = ucfirst((string)$this->prefix) . '_' . $name;
        $row = $this->connection->fetchNumeric('SHOW GLOBAL STATUS LIKE \'' . $variable . '\'');

        return (int)($row[1] ?? 0);
    }
}
