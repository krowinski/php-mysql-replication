<?php

declare(strict_types=1);

namespace MySQLReplication\BinLog;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Config\Config;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\Gtid\GtidCollection;
use MySQLReplication\Repository\RepositoryInterface;
use MySQLReplication\Socket\SocketInterface;
use MySQLReplication\Socket\TlsSocketInterface;
use Psr\Log\LoggerInterface;

class BinLogSocketConnect
{
    private const COM_BINLOG_DUMP = 0x12;
    private const COM_REGISTER_SLAVE = 0x15;
    private const COM_BINLOG_DUMP_GTID = 0x1e;
    private const AUTH_SWITCH_PACKET = 254;
    private const AUTH_MORE_DATA_PACKET = 0x01;
    private const PERFORM_FULL_AUTHENTICATION = 0x04;
    private const CLIENT_SSL = 1 << 11;
    /**
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_replication_semisync.html
     */
    private const SEMI_SYNC_INDICATOR = 0xef;
    /**
     * https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_connection_phase.html 00 FE
     */
    private array $packageOkHeader = [0, 1, 254];
    private int $binaryDataMaxLength = 16777215;
    private bool $checkSum = false;
    private bool $semiSyncEnabled = false;
    /** Number of the last packet read; an answer during the connection phase carries the next one. */
    private int $lastSequence = 0;
    private BinLogCurrent $binLogCurrent;
    private BinLogServerInfo $binLogServerInfo;

    public function __construct(
        private readonly RepositoryInterface $repository,
        private readonly SocketInterface $socket,
        private readonly LoggerInterface $logger,
        private readonly Config $config
    ) {
        $this->binLogCurrent = new BinLogCurrent();

        $this->socket->connectToStream($config->host, $config->port);

        $this->logger->debug('Connected to ' . $config->host . ':' . $config->port);

        $this->binLogServerInfo = BinLogServerInfo::make($this->getResponse(false), $this->repository->getVersion());

        $this->logger->debug('Server version name: ' . $this->binLogServerInfo->versionName . ', revision: ' . $this->binLogServerInfo->versionRevision);


        $this->authenticate($this->binLogServerInfo->authPlugin);
        $this->getBinlogStream();
    }

    public function getBinLogServerInfo(): BinLogServerInfo
    {
        return $this->binLogServerInfo;
    }

    public function getResponse(bool $checkResponse = true): string
    {
        $header = $this->socket->readFromSocket(4);
        if ($header === '') {
            return '';
        }
        $dataLength = BinaryDataReader::unpack('V', $header[0] . $header[1] . $header[2] . chr(0))[1];
        $isMaxDataLength = $dataLength === $this->binaryDataMaxLength;

        $this->lastSequence = isset($header[3]) ? ord($header[3]) : 0;

        $result = $this->socket->readFromSocket($dataLength);
        if ($checkResponse === true) {
            $this->isWriteSuccessful($result);
        }

        // https://dev.mysql.com/doc/internals/en/sending-more-than-16mbyte.html
        while ($isMaxDataLength) {
            $header = $this->socket->readFromSocket(4);
            if ($header === '') {
                return $result;
            }
            $dataLength = BinaryDataReader::unpack('V', $header[0] . $header[1] . $header[2] . chr(0))[1];
            $isMaxDataLength = $dataLength === $this->binaryDataMaxLength;
            $next_result = $this->socket->readFromSocket($dataLength);
            $result .= $next_result;
        }

        return $result;
    }

    public function getBinLogCurrent(): BinLogCurrent
    {
        return $this->binLogCurrent;
    }

    public function getCheckSum(): bool
    {
        return $this->checkSum;
    }

    public function getSemiSyncEnabled(): bool
    {
        return $this->semiSyncEnabled;
    }

    /**
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_replication_semisync.html
     */
    public function sendSemiSyncAck(string $binLogPosition): void
    {
        $payload = chr(self::SEMI_SYNC_INDICATOR)
            . BinaryDataReader::pack64bit((int)$binLogPosition)
            . $this->binLogCurrent->getBinFileName();

        $this->socket->writeToSocket(pack('V', strlen($payload)) . $payload);

        $this->logger->debug('Semi-sync ACK sent for ' . $this->binLogCurrent->getBinFileName() . ':' . $binLogPosition);
    }

    private function isWriteSuccessful(string $data): void
    {
        $head = ord($data[0]);
        if (!in_array($head, $this->packageOkHeader, true)) {
            $errorCode = BinaryDataReader::unpack('v', $data[1] . $data[2])[1];
            $errorMessage = '';
            $packetLength = strlen($data);
            for ($i = 9; $i < $packetLength; ++$i) {
                $errorMessage .= $data[$i];
            }

            throw new BinLogException($errorMessage, $errorCode);
        }
    }

    private function authenticate(BinLogAuthPluginMode $authPlugin): void
    {
        $this->logger->debug('Trying to authenticate user: ' . $this->config->user . ' using ' . $authPlugin->value . ' default plugin');

        $capabilities = self::getCapabilities();
        if ($this->config->ssl) {
            $capabilities |= self::CLIENT_SSL;
        }
        $header = pack('V', $capabilities) . pack('V', $this->binaryDataMaxLength) . chr(33) . str_repeat(chr(0), 23);

        if ($this->config->ssl) {
            // SSLRequest: the start of the handshake response, after which both sides switch to TLS
            $this->writeAuthPacket($header);
            $this->enableTls();
        }

        $auth = $this->getAuthData($authPlugin, $this->binLogServerInfo->salt);
        $this->writeAuthPacket(
            $header . $this->config->user . chr(0) . chr(strlen($auth) & 0xFF) . $auth . $authPlugin->value . chr(0)
        );
        $response = $this->getResponse();

        if (isset($response[0]) && ord($response[0]) === self::AUTH_SWITCH_PACKET) {
            // skip AUTH_SWITCH_PACKET byte
            $offset = 1;
            $authPlugin = BinLogAuthPluginMode::make(BinaryDataReader::decodeNullLength($response, $offset));
            $salt = BinaryDataReader::decodeNullLength($response, $offset);

            $this->logger->debug('Auth switch packet received, switching to ' . $authPlugin->value);

            $this->writeAuthPacket($this->getAuthData($authPlugin, $salt));
            $response = $this->getResponse();
        }

        if ($authPlugin === BinLogAuthPluginMode::CachingSha2Password) {
            $this->finishCachingSha2Authentication($response);
        }

        $this->logger->debug('User authenticated');
    }

    /**
     * caching_sha2_password answers with AuthMoreData (0x01) before the final OK, which must be read here so that
     * later commands each see their own response.
     *
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_caching_sha2_authentication_exchanges.html
     */
    private function finishCachingSha2Authentication(string $response): void
    {
        if (!isset($response[0]) || ord($response[0]) !== self::AUTH_MORE_DATA_PACKET) {
            return;
        }

        if (isset($response[1]) && ord($response[1]) === self::PERFORM_FULL_AUTHENTICATION) {
            // the password itself is sent, which is only safe over TLS or a local Unix socket
            if (!$this->config->ssl && !$this->config->isUnixSocket()) {
                throw new BinLogException(
                    'caching_sha2_password full authentication required (the user is not in the server auth cache). ' .
                    'Connect with ssl enabled or through a Unix socket.',
                    0
                );
            }
            $this->writeAuthPacket($this->config->password . chr(0));
        }

        // after fast_auth_success or the password: the final OK
        $this->getResponse();
    }

    private function writeAuthPacket(string $payload): void
    {
        // the SSLRequest is followed by the handshake response without a packet from the server in between
        $this->socket->writeToSocket(substr(pack('V', strlen($payload)), 0, 3) . chr(++$this->lastSequence) . $payload);
    }

    private function enableTls(): void
    {
        if (!$this->socket instanceof TlsSocketInterface) {
            throw new BinLogException('ssl is enabled, but the socket implementation does not support TLS', 0);
        }

        $options = [
            'verify_peer' => $this->config->sslVerify,
            'verify_peer_name' => $this->config->sslVerify,
            'peer_name' => trim($this->config->host, '[]'),
        ];
        foreach (['cafile' => $this->config->sslCa, 'local_cert' => $this->config->sslCert, 'local_pk' => $this->config->sslKey] as $name => $path) {
            if ($path !== '') {
                $options[$name] = $path;
            }
        }

        $this->socket->enableTls($options);
        $this->logger->debug('TLS enabled');
    }

    private function getAuthData(?BinLogAuthPluginMode $authPlugin, string $salt): string
    {
        if ($authPlugin === BinLogAuthPluginMode::MysqlNativePassword) {
            return $this->authenticateMysqlNativePasswordPlugin($salt);
        }

        if ($authPlugin === BinLogAuthPluginMode::CachingSha2Password) {
            return $this->authenticateCachingSha2PasswordPlugin($salt);
        }

        return '';
    }

    private function authenticateCachingSha2PasswordPlugin(string $salt): string
    {
        $hash1 = hash('sha256', $this->config->password, true);
        $hash2 = hash('sha256', $hash1, true);
        $hash3 = hash('sha256', $hash2 . $salt, true);
        return $hash1 ^ $hash3;
    }

    private function authenticateMysqlNativePasswordPlugin(string $salt): string
    {
        $hash1 = sha1($this->config->password, true);
        $hash2 = sha1($salt . sha1(sha1($this->config->password, true), true), true);
        return $hash1 ^ $hash2;
    }

    /**
     * https://dev.mysql.com/doc/dev/mysql-server/latest/group__group__cs__capabilities__flags.html
     * https://github.com/siddontang/mixer/blob/master/doc/protocol.txt
     */
    private static function getCapabilities(): int
    {
        $noSchema = 1 << 4;
        $longPassword = 1;
        $longFlag = 1 << 2;
        $transactions = 1 << 13;
        $secureConnection = 1 << 15;
        $protocol41 = 1 << 9;
        $authPlugin = 1 << 19;

        return $longPassword | $longFlag | $transactions | $protocol41 | $secureConnection | $noSchema | $authPlugin;
    }

    private function getBinlogStream(): void
    {
        if (!$this->repository->isRowFormat()) {
            throw new BinLogException(MySQLReplicationException::BINLOG_FORMAT_NOT_ROW, MySQLReplicationException::BINLOG_FORMAT_NOT_ROW_CODE);
        }

        if (!$this->repository->isRowImageFull()) {
            $this->logger->warning('binlog_row_image is not FULL - row events may contain partial column data.');
        }

        $this->checkSum = $this->repository->isCheckSum();
        if ($this->checkSum) {
            $this->executeSQL('SET @master_binlog_checksum = @@global.binlog_checksum');
        }

        if ($this->config->heartbeatPeriod > 0.00) {
            // master_heartbeat_period is in nanoseconds
            if (BinLogServerInfo::isMySql84OrNewer($this->repository->getVersion())) {
                $this->executeSQL('SET @source_heartbeat_period = ' . $this->config->heartbeatPeriod * 1000000000);
            } else {
                $this->executeSQL('SET @master_heartbeat_period = ' . $this->config->heartbeatPeriod * 1000000000);
            }

            $this->logger->debug('Heartbeat period set to ' . $this->config->heartbeatPeriod . ' seconds');
        }

        if ($this->config->slaveUuid !== '') {
            $this->executeSQL('SET @slave_uuid = \'' . $this->config->slaveUuid . '\', @replica_uuid = \'' . $this->config->slaveUuid . '\'');

            $this->logger->debug('Slave uuid set to ' . $this->config->slaveUuid);
        }

        if ($this->config->semiSync) {
            if ($this->repository->isSemiSyncEnabled()) {
                // MySQL 8.4 and newer listen for the "replica" name, older servers and MariaDB for the "slave" one
                $this->executeSQL('SET @rpl_semi_sync_slave = 1, @rpl_semi_sync_replica = 1');
                $this->semiSyncEnabled = true;

                $this->logger->debug('Semi-sync replication enabled');
            } else {
                $this->logger->warning('Semi-sync replication requested but the master does not have it enabled ' . '(rpl_semi_sync_master_enabled/rpl_semi_sync_source_enabled is not ON) - ' . 'falling back to asynchronous replication.');
            }
        }

        // without it MariaDB treats us as an old replica: it rewrites GTID events and cannot send XA ones
        if ($this->binLogServerInfo->isMariaDb()) {
            $this->executeSQL('SET @mariadb_slave_capability = 4');
        }

        $this->registerSlave();

        $mariaDbGtid = $this->config->mariaDbGtid;
        $gtid = $this->config->gtid;

        // no explicit position given - ask the master for its current GTID set
        // and start streaming from there instead of falling back to file+position
        if ($this->config->gtidAutoPosition && $mariaDbGtid === '' && $gtid === '') {
            if ($this->binLogServerInfo->isMariaDb()) {
                $mariaDbGtid = $this->repository->getGtidExecuted();
            } else {
                $gtid = $this->repository->getGtidExecuted();
            }
        }

        if ($mariaDbGtid !== '') {
            $this->setBinLogDumpMariaGtid($mariaDbGtid);
        }
        if ($gtid !== '') {
            $this->setBinLogDumpGtid($gtid);
        } else {
            $this->setBinLogDump();
        }
    }

    private function executeSQL(string $sql): void
    {
        $this->socket->writeToSocket(pack('VC', strlen($sql) + 1, 0x03) . $sql);
        $this->getResponse();
    }

    /**
     * @see https://dev.mysql.com/doc/internals/en/com-register-slave.html
     */
    private function registerSlave(): void
    {
        $host = (string)gethostname();
        $hostLength = strlen($host);
        $userLength = strlen($this->config->user);
        $passLength = strlen($this->config->password);

        $data = pack('V', 18 + $hostLength + $userLength + $passLength);
        $data .= chr(self::COM_REGISTER_SLAVE);
        $data .= pack('V', $this->config->slaveId);
        $data .= pack('C', $hostLength);
        $data .= $host;
        $data .= pack('C', $userLength);
        $data .= $this->config->user;
        $data .= pack('C', $passLength);
        $data .= $this->config->password;
        $data .= pack('v', $this->config->port);
        $data .= pack('V', 0);
        $data .= pack('V', 0);

        $this->socket->writeToSocket($data);
        $this->getResponse();

        $this->logger->debug('Slave registered with id ' . $this->config->slaveId);
    }

    private function setBinLogDumpMariaGtid(string $mariaDbGtid): void
    {
        $this->executeSQL('SET @slave_connect_state = \'' . $mariaDbGtid . '\'');
        $this->executeSQL('SET @slave_gtid_strict_mode = 0');
        $this->executeSQL('SET @slave_gtid_ignore_duplicates = 0');

        $this->binLogCurrent->setMariaDbGtid($mariaDbGtid);

        $this->logger->debug('Set Maria GTID to start from: ' . $mariaDbGtid);
    }

    private function setBinLogDumpGtid(string $gtid): void
    {
        $collection = GtidCollection::makeCollectionFromString($gtid);

        $data = pack('V', 26 + $collection->getEncodedLength()) . chr(self::COM_BINLOG_DUMP_GTID);
        $data .= pack('v', 0);
        $data .= pack('V', $this->config->slaveId);
        $data .= pack('V', 3);
        $data .= chr(0);
        $data .= chr(0);
        $data .= chr(0);
        $data .= BinaryDataReader::pack64bit(4);
        $data .= pack('V', $collection->getEncodedLength());
        $data .= $collection->getEncoded();

        // no response to read: what comes back is already the stream, starting with a ROTATE event
        $this->socket->writeToSocket($data);

        $this->binLogCurrent->setGtid((string)$collection);

        $this->logger->debug('Set GTID to start from: ' . $gtid);
    }

    /**
     * 1              [12] COM_BINLOG_DUMP
     * 4              binlog-pos
     * 2              flags
     * 4              server-id
     * string[EOF]    binlog-filename
     */
    private function setBinLogDump(): void
    {
        $binFilePos = $this->config->binLogPosition;
        $binFileName = $this->config->binLogFileName;
        // if not set start from newest binlog
        if ($binFilePos === '' && $binFileName === '') {
            $masterStatusDTO = $this->repository->getMasterStatus();
            $binFilePos = $masterStatusDTO->position;
            $binFileName = $masterStatusDTO->file;
        }

        $data = pack('V', strlen($binFileName) + 11) . chr(self::COM_BINLOG_DUMP);
        $data .= pack('V', $binFilePos);
        $data .= pack('v', 0);
        $data .= pack('V', $this->config->slaveId);
        $data .= $binFileName;

        // no response to read: what comes back is already the stream, starting with a ROTATE event
        $this->socket->writeToSocket($data);

        $this->binLogCurrent->setBinLogPosition($binFilePos);
        $this->binLogCurrent->setBinFileName($binFileName);

        $this->logger->debug('Set binlog to start from: ' . $binFileName . ':' . $binFilePos);
    }
}
