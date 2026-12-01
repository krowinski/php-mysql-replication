<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\BinLog;

use MySQLReplication\BinLog\BinLogSocketConnect;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Repository\MasterStatusDTO;
use MySQLReplication\Repository\RepositoryInterface;
use MySQLReplication\Socket\TlsSocketInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The connection phase against a scripted server, for what a real one cannot be made to do on demand.
 */
class ConnectionHandshakeTest extends TestCase
{
    public function testShouldPassTheCertificateSettingsToTheSocket(): void
    {
        $socket = $this->makeSocket([$this->greeting(), $this->ok(), ...$this->setupAnswers()]);

        $this->connect(
            $socket,
            (new ConfigBuilder())->withSsl()->withSslCa('/ca.pem')->withSslClientCertificate('/cert.pem', '/key.pem')
        );

        self::assertSame('/ca.pem', $socket->tlsOptions['cafile']);
        self::assertSame('/cert.pem', $socket->tlsOptions['local_cert']);
        self::assertSame('/key.pem', $socket->tlsOptions['local_pk']);
        // SSLRequest is packet 1, the handshake response packet 2
        self::assertSame([1, 2], [ord($socket->written[0][3]), ord($socket->written[1][3])]);
    }

    public function testShouldUseTheSourceHeartbeatVariableOnMySql84(): void
    {
        $socket = $this->makeSocket([$this->greeting(), $this->ok(), $this->ok(), ...$this->setupAnswers()]);

        $this->connect($socket, (new ConfigBuilder())->withHeartbeatPeriod(2), '8.4.0');

        self::assertStringContainsString('SET @source_heartbeat_period = 2000000000', implode('', $socket->written));
    }

    public function testShouldReturnAnEmptyResponseWhenNoHeaderArrives(): void
    {
        $socket = $this->makeSocket([$this->greeting(), $this->ok(), ...$this->setupAnswers()]);
        $connection = $this->connect($socket, new ConfigBuilder());

        self::assertSame('', $connection->getResponse());
    }

    public function testShouldKeepWhatArrivedWhenAMaximumLengthPacketHasNoContinuation(): void
    {
        $socket = $this->makeSocket([$this->greeting(), $this->ok(), ...$this->setupAnswers()]);
        $connection = $this->connect($socket, new ConfigBuilder());
        $socket->queue(str_repeat("\x00", 0xFFFFFF));

        self::assertSame(0xFFFFFF, strlen($connection->getResponse()));
    }

    private function connect(object $socket, ConfigBuilder $config, string $version = '8.0.40'): BinLogSocketConnect
    {
        $repository = $this->createStub(RepositoryInterface::class);
        $repository->method('getVersion')->willReturn($version);
        $repository->method('isRowFormat')->willReturn(true);
        $repository->method('isRowImageFull')->willReturn(true);
        $repository->method('getMasterStatus')->willReturn(new MasterStatusDTO('4', 'binlog.000001'));

        return new BinLogSocketConnect(
            $repository,
            $socket,
            new NullLogger(),
            $config->withUser('user')->withHost('127.0.0.1')->withPassword('secret')->build()
        );
    }

    private function greeting(): string
    {
        return chr(10) . "8.0.40\x00" . pack('V', 1) . str_repeat('a', 8) . "\x00" . pack('v', 0xFFFF) . chr(33)
            . pack('v', 2) . pack('v', 0xFFFF) . chr(21) . str_repeat("\x00", 10) . str_repeat('b', 12) . "\x00"
            . "caching_sha2_password\x00";
    }

    private function ok(): string
    {
        return "\x00\x00\x00\x02\x00\x00\x00";
    }

    /**
     * Answer to COM_REGISTER_SLAVE.
     *
     * @return list<string>
     */
    private function setupAnswers(): array
    {
        return [$this->ok()];
    }

    private function makeSocket(array $packets): object
    {
        $socket = new class () implements TlsSocketInterface {
            /** @var list<string> */
            public array $written = [];
            public array $tlsOptions = [];
            private array $reads = [];

            public function queue(string $payload): void
            {
                $this->reads[] = substr(pack('V', strlen($payload)), 0, 3) . chr(count($this->reads) % 256);
                $this->reads[] = $payload;
            }

            public function connectToStream(string $host, int $port): void
            {
            }

            public function enableTls(array $options): void
            {
                $this->tlsOptions = $options;
            }

            public function readFromSocket(int $length): string
            {
                return (string)array_shift($this->reads);
            }

            public function writeToSocket(string $data): void
            {
                $this->written[] = $data;
            }
        };
        array_map($socket->queue(...), $packets);

        return $socket;
    }
}
