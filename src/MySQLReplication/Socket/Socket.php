<?php

declare(strict_types=1);

namespace MySQLReplication\Socket;

use InvalidArgumentException;

/**
 * Transport over PHP streams: TCP (IPv4 and IPv6) or a Unix socket, with optional TLS.
 *
 * The stream is non-blocking and every wait goes through stream_select(), so the timeout always measures the
 * time without progress, whatever interrupts the wait.
 *
 * Reads are silenced with "@", everything else through quietly(), which also keeps the message of a failure.
 */
class Socket implements TlsSocketInterface
{
    /** The largest timeout a timeval's seconds field holds on every platform. */
    private const MAX_TIMEOUT_SECONDS = 2147483647.0;

    /** A smaller timeout is raised to this one, so it can never round down to "wait forever". */
    private const MIN_TIMEOUT_SECONDS = 0.001;

    private const WRITE_CHUNK_LENGTH = 1048576;

    public const UNIX_PREFIX = 'unix://';

    /** fread() allocates what it is asked for before reading, while one call returns far less. */
    private const READ_CHUNK_LENGTH = 65536;

    /** @var resource|null */
    private $stream;

    /**
     * Declared with a default rather than promoted, so a subclass with its own constructor keeps the
     * previous unlimited behaviour.
     */
    private float $timeoutSeconds = 0.0;

    /** The last warning or notice of a stream call, which is where PHP reports why it failed. */
    private string $lastError = '';

    /**
     * @param float $timeoutSeconds How long connect, a read or a write may wait without any progress; 0 waits
     *                              forever. The smallest timeout is 1 ms. With heartbeatPeriod set, a replication
     *                              source sends an event or a heartbeat at least once per period, so a
     *                              timeout of several periods turns a silently dropped connection into a
     *                              SocketException. Without heartbeats (heartbeatPeriod is 0 by default) an
     *                              idle stream also times out. Signals that interrupt a wait do not extend the
     *                              timeout.
     */
    public function __construct(float $timeoutSeconds = 0.0)
    {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds < 0.0 || $timeoutSeconds > self::MAX_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException('The socket timeout must be 0 (disabled) or a finite positive number of seconds.');
        }

        $this->timeoutSeconds = $timeoutSeconds > 0.0 ? max($timeoutSeconds, self::MIN_TIMEOUT_SECONDS) : 0.0;
    }

    public function __destruct()
    {
        if ($this->stream === null) {
            return;
        }

        // A dead connection cannot shut down cleanly; that is not an error worth a warning here.
        $this->quietly(fn () => stream_socket_shutdown($this->stream, STREAM_SHUT_RDWR));
        $this->quietly(fn () => fclose($this->stream));
    }

    /**
     * @param string $host a host name, an IPv4 or IPv6 address, or unix:///path/to/mysqld.sock
     */
    public function connectToStream(string $host, int $port): void
    {
        if (str_starts_with($host, self::UNIX_PREFIX)) {
            $address = $host;
        } else {
            $address = 'tcp://' . (str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host) . ':' . $port;
        }

        $errorCode = 0;
        $errorMessage = '';
        $started = hrtime(true);
        // Failures are reported as a SocketException, which callers treat as retryable, never as a warning that
        // a framework error handler (Laravel's) would turn into an ErrorException bypassing the reconnect path.
        $stream = $this->quietly(function () use ($address, &$errorCode, &$errorMessage) {
            return stream_socket_client(
                $address,
                $errorCode,
                $errorMessage,
                $this->timeoutSeconds > 0.0 ? $this->timeoutSeconds : -1
            );
        });

        if (!is_resource($stream)) {
            $errorCode = is_int($errorCode) ? $errorCode : 0;
            if ($this->timeoutSeconds > 0.0 && $this->secondsSince($started) >= $this->timeoutSeconds) {
                throw new SocketException(sprintf(SocketException::SOCKET_CONNECT_TIMEOUT_MESSAGE, $this->timeoutSeconds, $errorCode), SocketException::SOCKET_CONNECT_TIMEOUT_CODE);
            }

            throw new SocketException(
                SocketException::SOCKET_UNABLE_TO_CREATE_MESSAGE . (is_string($errorMessage) && $errorMessage !== '' ? $errorMessage : $this->lastError),
                $errorCode !== 0 ? $errorCode : SocketException::SOCKET_UNABLE_TO_CREATE_CODE
            );
        }

        $this->stream = $stream;
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);
        $this->keepAlive($stream);
    }

    public function enableTls(array $options): void
    {
        $stream = $this->getStream();
        foreach ($options as $name => $value) {
            stream_context_set_option($stream, 'ssl', $name, $value);
        }

        $idleSince = hrtime(true);
        while (true) {
            $result = $this->quietly(static fn () => stream_socket_enable_crypto(
                $stream,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            ));
            if ($result === true) {
                return;
            }
            // 0: the handshake needs more data from the server
            if ($result === false || !$this->wait(false, $idleSince)) {
                throw new SocketException(
                    SocketException::SOCKET_TLS_FAILED_MESSAGE . ($this->lastError !== '' ? $this->lastError : 'timed out'),
                    SocketException::SOCKET_TLS_FAILED_CODE
                );
            }
        }
    }

    public function readFromSocket(int $length): string
    {
        // A payload of exactly 16,777,215 bytes (or a multiple) ends with an empty packet: nothing to read.
        if ($length <= 0) {
            return '';
        }

        $stream = $this->getStream();

        // The common case, taken for every event of a busy stream: one read returns the whole packet. Read before
        // waiting, as TLS may already hold decrypted bytes that select() knows nothing about.
        // Unlike the other calls here (see quietly()), this one is silenced with "@": that suffices for an error
        // handler that honours error_reporting(), as Laravel's and Symfony's do, and a handler of our own around
        // every read costs more than the read.
        $chunk = @fread($stream, min($length, self::READ_CHUNK_LENGTH));
        if (is_string($chunk) && strlen($chunk) === $length) {
            return $chunk;
        }

        return $this->readRemainder($stream, $length, $chunk);
    }

    /**
     * Finishes a read whose first call returned less than the packet: the rest is still on its way, or the
     * connection is gone.
     *
     * @param resource $stream
     */
    private function readRemainder($stream, int $length, string|false $chunk): string
    {
        $data = '';
        $idleSince = hrtime(true);

        while (true) {
            if (!is_string($chunk)) {
                // e.g. a reset connection, for which streams report no errno
                throw new SocketException(SocketException::SOCKET_DISCONNECTED_MESSAGE, SocketException::SOCKET_DISCONNECTED_CODE);
            }

            if ($chunk !== '') {
                $data .= $chunk;
                if (strlen($data) === $length) {
                    return $data;
                }
                $idleSince = hrtime(true);
            } else {
                if (feof($stream)) {
                    throw new SocketException(SocketException::SOCKET_DISCONNECTED_MESSAGE, SocketException::SOCKET_DISCONNECTED_CODE);
                }

                if (!$this->wait(false, $idleSince)) {
                    throw new SocketException(sprintf(SocketException::SOCKET_READ_TIMEOUT_MESSAGE, $this->timeoutSeconds, strlen($data), $length), SocketException::SOCKET_READ_TIMEOUT_CODE);
                }
            }

            $chunk = @fread($stream, max(1, min($length - strlen($data), self::READ_CHUNK_LENGTH)));
        }
    }

    public function writeToSocket(string $data): void
    {
        $stream = $this->getStream();
        $length = strlen($data);
        $written = 0;
        $idleSince = hrtime(true);

        while ($written < $length) {
            $chunk = substr($data, $written, self::WRITE_CHUNK_LENGTH);
            $sent = $this->quietly(static fn () => fwrite($stream, $chunk));

            if (!is_int($sent)) {
                throw new SocketException(SocketException::SOCKET_UNABLE_TO_WRITE_MESSAGE . $this->lastError, SocketException::SOCKET_UNABLE_TO_WRITE_CODE);
            }

            if ($sent > 0) {
                $written += $sent;
                $idleSince = hrtime(true);
                continue;
            }

            if (feof($stream)) {
                throw new SocketException(SocketException::SOCKET_UNABLE_TO_WRITE_MESSAGE . 'connection closed', SocketException::SOCKET_UNABLE_TO_WRITE_CODE);
            }

            if (!$this->wait(true, $idleSince)) {
                throw new SocketException(sprintf(SocketException::SOCKET_WRITE_TIMEOUT_MESSAGE, $written, $length, $this->timeoutSeconds), SocketException::SOCKET_WRITE_TIMEOUT_CODE);
            }
        }
    }

    /**
     * Waits until the stream can be read or written.
     *
     * @param int|float $idleSince hrtime(true) at the last progress
     *
     * @return bool false when the timeout since the last progress has run out
     */
    private function wait(bool $forWrite, int|float $idleSince): bool
    {
        while (true) {
            $seconds = null;
            $microseconds = 0;
            if ($this->timeoutSeconds > 0.0) {
                $remaining = $this->timeoutSeconds - $this->secondsSince($idleSince);
                if ($remaining <= 0.0) {
                    return false;
                }
                $seconds = (int)$remaining;
                $microseconds = (int)(($remaining - $seconds) * 1_000_000);
            }

            $read = $forWrite ? [] : [$this->getStream()];
            $write = $forWrite ? [$this->getStream()] : [];
            $except = [];
            $ready = $this->quietly(static function () use (&$read, &$write, &$except, $seconds, $microseconds) {
                return stream_select($read, $write, $except, $seconds, $microseconds);
            });

            if ($ready === false && !str_contains($this->lastError, 'Interrupted system call')) {
                throw new SocketException($this->lastError, SocketException::SOCKET_DISCONNECTED_CODE);
            }
            if ($ready > 0) {
                return true;
            }
            // interrupted by a signal, or nothing yet: the next round waits only for what is left
        }
    }

    /**
     * Streams have no option for TCP keepalive; it can be set only when ext-sockets is installed.
     *
     * @param resource $stream
     */
    private function keepAlive($stream): void
    {
        if (!function_exists('socket_import_stream')) {
            return;
        }

        $this->quietly(static function () use ($stream): void {
            $socket = socket_import_stream($stream);
            if ($socket !== false) {
                // not available on Unix sockets, which have no use for it
                socket_set_option($socket, SOL_SOCKET, SO_KEEPALIVE, 1);
            }
        });
    }

    /**
     * @return resource
     */
    private function getStream()
    {
        if ($this->stream === null) {
            throw new SocketException(SocketException::SOCKET_DISCONNECTED_MESSAGE, SocketException::SOCKET_DISCONNECTED_CODE);
        }

        return $this->stream;
    }

    /**
     * Runs a stream call without letting its warnings reach the application's error handler, keeping the message.
     */
    private function quietly(callable $call): mixed
    {
        $this->lastError = '';
        set_error_handler(function (int $level, string $message): bool {
            $this->lastError = $message;

            return true;
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private function secondsSince(int|float $since): float
    {
        return (hrtime(true) - $since) / 1e9;
    }
}
