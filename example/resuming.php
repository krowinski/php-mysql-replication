<?php

declare(strict_types=1);

namespace example;

error_reporting(E_ALL);
date_default_timezone_set('UTC');
include __DIR__ . '/../vendor/autoload.php';

use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\MySQLReplicationFactory;

/**
 * Your db configuration @see ConfigBuilder for more options
 */
$binLogStream = new MySQLReplicationFactory(
    BinLogBootstrap::startFromPosition(new ConfigBuilder())
        ->withUser(getenv('DB_USER') ?: 'root')
        ->withHost(getenv('DB_HOST') ?: '127.0.0.1')
        ->withPort((int) (getenv('DB_PORT') ?: 3306))
        ->withPassword(getenv('DB_PASSWORD') ?: 'root')
        ->build()
);

class MyEventSubscribers extends EventSubscribers
{
    /**
     * @param EventDTO $event (your own handler more in EventSubscribers class )
     */
    public function allEvents(EventDTO $event): void
    {
        // all events got __toString() implementation
        echo $event;

        // all events got JsonSerializable implementation
        //echo json_encode($event, JSON_PRETTY_PRINT);

        echo 'Memory usage ' . round(memory_get_usage() / 1048576, 2) . ' MB' . PHP_EOL;

        // Save the checkpoint after the event was handled. It moves only when a transaction ends, so after
        // a crash the unfinished transaction is delivered again (at-least-once): make your handlers idempotent.
        BinLogBootstrap::save($event->getEventInfo()->binLogCurrent);
    }
}

class BinLogBootstrap
{
    private static ?string $fileAndPath = null;

    public static function save(BinLogCurrent $binLogCurrent): void
    {
        echo 'saving file:' . $binLogCurrent->getBinFileName() . ', position:' . $binLogCurrent->getBinLogPosition() . ' bin log position' . PHP_EOL;

        // can be redis/nosql/file - something fast!
        // to speed up you can save every xxx time
        // you can also use signal handler for ctrl + c exiting script to wait for last event
        file_put_contents(self::getFileAndPath(), serialize($binLogCurrent));
    }

    public static function startFromPosition(ConfigBuilder $builder): ConfigBuilder
    {
        if (!is_file(self::getFileAndPath())) {
            return $builder;
        }

        /** @var BinLogCurrent $binLogCurrent */
        $binLogCurrent = unserialize(file_get_contents(self::getFileAndPath()));

        // the executed GTID set is known only if the saved run was started with GTIDs
        if ($binLogCurrent->getGtid() !== '') {
            echo 'starting from GTID set:' . $binLogCurrent->getGtid() . PHP_EOL;

            return $builder->withGtid($binLogCurrent->getGtid());
        }

        if ($binLogCurrent->getMariaDbGtid() !== '') {
            echo 'starting from MariaDB GTID:' . $binLogCurrent->getMariaDbGtid() . PHP_EOL;

            return $builder->withMariaDbGtid($binLogCurrent->getMariaDbGtid());
        }

        echo 'starting from file:' . $binLogCurrent->getBinFileName() . ', position:' . $binLogCurrent->getBinLogPosition() . ' bin log position' . PHP_EOL;

        return $builder
            ->withBinLogFileName($binLogCurrent->getBinFileName())
            ->withBinLogPosition($binLogCurrent->getBinLogPosition());
    }

    private static function getFileAndPath(): string
    {
        if (self::$fileAndPath === null) {
            self::$fileAndPath = sys_get_temp_dir() . '/bin-log-replicator-last-position';
        }
        return self::$fileAndPath;
    }
}

// register your events handler here
$binLogStream->registerSubscriber(new MyEventSubscribers());

// start consuming events
$binLogStream->run();
