<?php

declare(strict_types=1);

namespace MySQLReplication\Config;

use JsonSerializable;
use MySQLReplication\Socket\Socket;

readonly class Config implements JsonSerializable
{
    public function __construct(
        public string $user,
        public string $host,
        public int $port,
        public string $password,
        public string $charset,
        public string $gtid,
        public string $mariaDbGtid,
        public int $slaveId,
        public string $binLogFileName,
        public string $binLogPosition,
        public array $eventsOnly,
        public array $eventsIgnore,
        public array $tablesOnly,
        public array $databasesOnly,
        public int $tableCacheSize,
        public array $custom,
        public float $heartbeatPeriod,
        public string $slaveUuid,
        private array $tablesRegex = [],
        private array $databasesRegex = [],
        public bool $gtidAutoPosition = false,
        public bool $semiSync = false,
        public bool $useTableMapMetadata = true,
        public array $tablesIgnore = [],
        public array $databasesIgnore = [],
        public bool $skipUndecodableEvents = false,
        public bool $ssl = false,
        public bool $sslVerify = true,
        public string $sslCa = '',
        public string $sslCert = '',
        public string $sslKey = '',
    ) {
    }

    public function validate(): void
    {
        if ($this->host !== '' && !$this->isUnixSocket()) {
            $host = trim($this->host, '[]');
            $ip = gethostbyname($host);
            // gethostbyname() knows only IPv4: a name with just an AAAA record is valid too
            if (filter_var($ip, FILTER_VALIDATE_IP) === false && !checkdnsrr($host, 'AAAA')) {
                throw new ConfigException(ConfigException::IP_ERROR_MESSAGE, ConfigException::IP_ERROR_CODE);
            }
        }
        if (filter_var($this->port, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 0,
            ],
        ]) === false) {
            throw new ConfigException(ConfigException::PORT_ERROR_MESSAGE, ConfigException::PORT_ERROR_CODE);
        }
        if ($this->gtid !== '') {
            foreach (explode(',', $this->gtid) as $gtid) {
                if (!(bool)preg_match('/^([0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12})((?::[0-9-]+)+)$/', trim($gtid))) {
                    throw new ConfigException(ConfigException::GTID_ERROR_MESSAGE, ConfigException::GTID_ERROR_CODE);
                }
            }
        }
        if (filter_var($this->slaveId, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 0,
            ],
        ]) === false) {
            throw new ConfigException(ConfigException::SLAVE_ID_ERROR_MESSAGE, ConfigException::SLAVE_ID_ERROR_CODE);
        }
        if (bccomp((string)(int)$this->binLogPosition, '0') === -1) {
            throw new ConfigException(
                ConfigException::BIN_LOG_FILE_POSITION_ERROR_MESSAGE,
                ConfigException::BIN_LOG_FILE_POSITION_ERROR_CODE
            );
        }
        if (filter_var($this->tableCacheSize, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 0,
            ],
        ]) === false) {
            throw new ConfigException(ConfigException::TABLE_CACHE_SIZE_ERROR_MESSAGE, ConfigException::TABLE_CACHE_SIZE_ERROR_CODE);
        }
        if ($this->heartbeatPeriod !== 0.0 && false === ($this->heartbeatPeriod >= 0.001 && $this->heartbeatPeriod <= 4294967.0)) {
            throw new ConfigException(ConfigException::HEARTBEAT_PERIOD_ERROR_MESSAGE, ConfigException::HEARTBEAT_PERIOD_ERROR_CODE);
        }
    }


    public function checkDataBasesOnly(string $database): bool
    {
        if ($this->databasesOnly === [] && $this->databasesRegex === []) {
            return false;
        }

        return !in_array($database, $this->databasesOnly, true)
            && !self::matchNames($database, $this->databasesRegex);
    }


    public function checkTablesOnly(string $table): bool
    {
        if ($this->tablesOnly === [] && $this->tablesRegex === []) {
            return false;
        }

        return !in_array($table, $this->tablesOnly, true)
            && !self::matchNames($table, $this->tablesRegex);
    }

    public function checkDataBasesIgnore(string $database): bool
    {
        return in_array($database, $this->databasesIgnore, true);
    }

    public function checkTablesIgnore(string $table): bool
    {
        return in_array($table, $this->tablesIgnore, true);
    }

    public function checkEvent(int $type): bool
    {
        if ($this->eventsOnly !== [] && !in_array($type, $this->eventsOnly, true)) {
            return false;
        }

        return !$this->isEventIgnored($type);
    }

    public function isUnixSocket(): bool
    {
        return str_starts_with($this->host, Socket::UNIX_PREFIX);
    }

    public function isEventIgnored(int $type): bool
    {
        return in_array($type, $this->eventsIgnore, true);
    }

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }

    /**
     * Returns only the settings explicitly set via ConfigBuilder (as opposed to left at their default value).
     */
    public function toArray(): array
    {
        $settings = $this->jsonSerialize();
        if (isset($settings['password'])) {
            $settings['password'] = '*censored*';
        }
        return $settings;
    }

    private static function matchNames(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ((bool)preg_match($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
