<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Socket;

use MySQLReplication\Socket\Socket;
use MySQLReplication\Socket\SocketException;
use PHPUnit\Framework\TestCase;

class SocketFailureTest extends TestCase
{
    public function testShouldReportARefusedConnection(): void
    {
        // a port that was just free, with nobody listening
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string)stream_socket_get_name($server, false);
        fclose($server);

        $this->expectException(SocketException::class);
        $this->expectExceptionMessage(SocketException::SOCKET_UNABLE_TO_CREATE_MESSAGE);

        (new Socket(1.0))->connectToStream('127.0.0.1', (int)substr($name, strrpos($name, ':') + 1));
    }

    public function testShouldRefuseToReadBeforeConnecting(): void
    {
        $this->expectException(SocketException::class);
        $this->expectExceptionCode(SocketException::SOCKET_DISCONNECTED_CODE);

        (new Socket())->readFromSocket(1);
    }

    public function testShouldBeDestroyedWithoutEverConnecting(): void
    {
        $socket = new Socket();
        unset($socket);

        $this->addToAssertionCount(1);
    }

    public function testShouldReportAWriteToAClosedConnection(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string)stream_socket_get_name($server, false);
        $socket = new Socket(2.0);
        $socket->connectToStream('127.0.0.1', (int)substr($name, strrpos($name, ':') + 1));
        fclose(stream_socket_accept($server, 1.0));
        fclose($server);

        $this->expectException(SocketException::class);
        $this->expectExceptionCode(SocketException::SOCKET_UNABLE_TO_WRITE_CODE);

        // the first writes may still be accepted locally
        for ($i = 0; $i < 20; ++$i) {
            $socket->writeToSocket(str_repeat('x', 65536));
            usleep(10000);
        }
    }
}
