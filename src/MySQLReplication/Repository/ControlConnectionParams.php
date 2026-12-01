<?php

declare(strict_types=1);

namespace MySQLReplication\Repository;

use MySQLReplication\Config\Config;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\Socket\Socket;
use PDO;
use Pdo\Mysql;

/**
 * Parameters of the second connection to the server, used for queries; it follows the same transport settings as
 * the replication stream.
 */
class ControlConnectionParams
{
    public static function from(Config $config): array
    {
        $params = [
            'user' => $config->user,
            'password' => $config->password,
            'driver' => 'pdo_mysql',
            'charset' => $config->charset,
        ];

        if ($config->isUnixSocket()) {
            $params['unix_socket'] = substr($config->host, strlen(Socket::UNIX_PREFIX));
        } else {
            $params['host'] = $config->host;
            $params['port'] = $config->port;
        }

        if ($config->ssl) {
            // mysqlnd turns TLS on only when at least one of these is set
            $options = [self::attribute('SSL_VERIFY_SERVER_CERT') => $config->sslVerify];
            if ($config->sslCa !== '') {
                $options[self::attribute('SSL_CA')] = $config->sslCa;
            } else {
                $options[self::attribute('SSL_CIPHER')] = 'DEFAULT';
            }
            if ($config->sslCert !== '') {
                $options[self::attribute('SSL_CERT')] = $config->sslCert;
                $options[self::attribute('SSL_KEY')] = $config->sslKey;
            }
            $params['driverOptions'] = $options;
        }

        return $params;
    }

    /**
     * PHP 8.4 moved the driver attributes to Pdo\Mysql and 8.5 deprecates the PDO::MYSQL_ATTR_* names, which are
     * all that PHP 8.2 and 8.3 have.
     */
    private static function attribute(string $name): int
    {
        $constant = class_exists(Mysql::class) ? Mysql::class . '::ATTR_' . $name : PDO::class . '::MYSQL_ATTR_' . $name;

        $value = constant($constant);

        return is_int($value) ? $value : throw new MySQLReplicationException('Unknown PDO attribute ' . $constant);
    }
}
