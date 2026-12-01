<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Socket;

use MySQLReplication\Socket\Socket;
use MySQLReplication\Socket\SocketException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * TLS against a local peer with a certificate for "localhost" signed by itself.
 */
#[RequiresPhpExtension('openssl')]
class SocketTlsTest extends TestCase
{
    private string $directory;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/socket-tls-' . getmypid() . '-' . random_int(0, 99999);
        mkdir($this->directory);

        file_put_contents(
            $this->directory . '/openssl.cnf',
            "[req]\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\n[ext]\nsubjectAltName=DNS:localhost\nbasicConstraints=CA:TRUE\n"
        );
        $options = ['config' => $this->directory . '/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $options);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1, $options), $certificate);
        openssl_pkey_export($key, $privateKey, null, $options);
        file_put_contents($this->directory . '/cert.pem', $certificate);
        file_put_contents($this->directory . '/server.pem', $certificate . $privateKey);
    }

    protected function tearDown(): void
    {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testShouldTalkOverAVerifiedConnection(): void
    {
        $socket = $this->connect();
        $socket->enableTls(['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'localhost', 'cafile' => $this->directory . '/cert.pem']);

        $socket->writeToSocket('ping');

        self::assertSame('pong:ping', $socket->readFromSocket(9));
    }

    public function testShouldRefuseACertificateForAnotherName(): void
    {
        $socket = $this->connect();

        $this->expectException(SocketException::class);
        $this->expectExceptionCode(SocketException::SOCKET_TLS_FAILED_CODE);

        $socket->enableTls(['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'db.example.com', 'cafile' => $this->directory . '/cert.pem']);
    }

    private function connect(): Socket
    {
        $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1], "\n";'
            . ' $c = stream_socket_accept($s, 5); stream_context_set_option($c, "ssl", "local_cert", $argv[1]);'
            . ' if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {'
            . ' $d = fread($c, 4); fwrite($c, "pong:" . $d); usleep(500000); }';
        $this->process = proc_open([PHP_BINARY, '-r', $script, $this->directory . '/server.pem'], [1 => ['pipe', 'w']], $this->pipes);

        $socket = new Socket(3.0);
        $socket->connectToStream('127.0.0.1', (int)fgets($this->pipes[1]));

        return $socket;
    }
}
