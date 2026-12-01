<?php

declare(strict_types=1);

namespace MySQLReplication\Event;

use MySQLReplication\Config\Config;
use MySQLReplication\Exception\MySQLReplicationException;
use Psr\Log\LoggerInterface;

/**
 * The stream holds row changes that cannot be turned into data.
 */
class UndecodableEventException extends MySQLReplicationException
{
    /**
     * Stops the stream, unless the configuration asks to skip such events.
     */
    public static function throwUnlessSkipped(
        Config $config,
        LoggerInterface $logger,
        EventInfo $eventInfo,
        string $reason
    ): void {
        $message = sprintf(
            'Undecodable event %s ending at %s:%s: %s',
            $eventInfo->getTypeName() ?? $eventInfo->type,
            $eventInfo->binLogCurrent->getBinFileName(),
            $eventInfo->pos,
            $reason
        );

        if (!$config->skipUndecodableEvents) {
            throw new self($message . '. Its changes would be lost; set skipUndecodableEvents to continue without them.');
        }

        $logger->warning($message . '. Skipped, its changes are lost.');
    }
}
