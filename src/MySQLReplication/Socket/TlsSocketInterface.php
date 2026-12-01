<?php

declare(strict_types=1);

namespace MySQLReplication\Socket;

/**
 * A transport that can switch an open connection to TLS. Kept apart from SocketInterface so that existing custom
 * implementations stay valid.
 */
interface TlsSocketInterface extends SocketInterface
{
    /**
     * @param array<string, mixed> $options PHP "ssl" stream context options
     */
    public function enableTls(array $options): void;
}
