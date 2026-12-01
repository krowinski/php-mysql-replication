<?php

declare(strict_types=1);

namespace MySQLReplication\Event;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\BinLog\BinLogSocketConnect;
use MySQLReplication\BinLog\CheckpointTracker;
use MySQLReplication\Config\Config;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\FormatDescriptionEventDTO;
use MySQLReplication\Event\DTO\HeartbeatDTO;
use MySQLReplication\Event\DTO\QueryDTO;
use MySQLReplication\Event\RowEvent\RowEventFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

readonly class Event
{
    private const MARIADB_DUMMY_QUERY = '# Dum';

    private const EOF_HEADER_VALUE = 254;

    /**
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_replication_semisync.html
     */
    private const SEMI_SYNC_INDICATOR = 0xef;

    private const SEMI_SYNC_ACK_REQUESTED = 0x01;

    private CheckpointTracker $checkpointTracker;

    public function __construct(
        private BinLogSocketConnect $binLogSocketConnect,
        private RowEventFactory $rowEventFactory,
        private EventDispatcherInterface $eventDispatcher,
        private CacheInterface $cache,
        private Config $config,
        private BinLogServerInfo $binLogServerInfo,
        private LoggerInterface $logger = new NullLogger(),
        private TransactionPayloadDecoder $payloadDecoder = new TransactionPayloadDecoder()
    ) {
        $this->checkpointTracker = new CheckpointTracker();
    }

    public function consume(): void
    {
        $rawResponse = $this->binLogSocketConnect->getResponse();

        // A binlog event is at minimum 1 status byte + 19 bytes of event header.
        // Any response shorter than 20 bytes cannot be a valid event packet — it
        // is most likely a leftover OK packet from an incomplete or misaligned
        // handshake (e.g. an un-drained auth response). Skip it and let the next
        // iteration read the real first event rather than crashing with a
        // TypeError on readInt32() when the buffer is too short.
        if (strlen($rawResponse) < 20) {
            return;
        }

        $binaryDataReader = new BinaryDataReader($rawResponse);

        // check EOF_Packet -> https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_eof_packet.html
        if ($binaryDataReader->readUInt8() === self::EOF_HEADER_VALUE) {
            return;
        }

        $semiSyncAckRequired = false;
        if ($this->binLogSocketConnect->getSemiSyncEnabled()) {
            $marker = $binaryDataReader->read(1);
            if ($marker !== '' && ord($marker) === self::SEMI_SYNC_INDICATOR) {
                $semiSyncAckRequired = $binaryDataReader->readUInt8() === self::SEMI_SYNC_ACK_REQUESTED;
            } else {
                $binaryDataReader->unread($marker);
            }
        }

        // decode all events data
        $eventInfo = $this->createEventInfo($binaryDataReader);

        $this->dispatch($this->makeEvent($eventInfo, $binaryDataReader));

        if ($semiSyncAckRequired) {
            $this->binLogSocketConnect->sendSemiSyncAck($eventInfo->pos);
        }
    }

    private function makeEvent(EventInfo $eventInfo, BinaryDataReader $binaryDataReader): ?EventDTO
    {
        // we always need these events to clean table maps and to move the checkpoint, even if they are ignored
        // always parse table map event but propagate when needed (we need this for creating table cache)
        if ($eventInfo->type === ConstEventType::TABLE_MAP_EVENT->value) {
            return $this->rowEventFactory->makeRowEvent($binaryDataReader, $eventInfo)
                ->makeTableMapDTO();
        }

        if ($eventInfo->type === ConstEventType::ROTATE_EVENT->value) {
            $this->cache->clear();
            $this->rowEventFactory->forgetFilteredTables();
            $rotateDTO = (new RotateEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeRotateEventDTO();
            $this->checkpointTracker->rotate($eventInfo->binLogCurrent, $rotateDTO->nextBinlog, $rotateDTO->position);

            return $rotateDTO;
        }

        if ($eventInfo->type === ConstEventType::GTID_LOG_EVENT->value) {
            $gtidDTO = (new GtidEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeGTIDLogDTO();
            $this->checkpointTracker->gtid($gtidDTO->gtid);

            return $gtidDTO;
        }

        if ($eventInfo->type === ConstEventType::HEARTBEAT_LOG_EVENT->value) {
            return new HeartbeatDTO($eventInfo);
        }

        if ($eventInfo->type === ConstEventType::MARIA_GTID_EVENT->value) {
            $mariaDbGtidDTO = (new MariaDbGtidEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeMariaDbGTIDLogDTO();
            $this->checkpointTracker->mariaDbGtid(
                $mariaDbGtidDTO->domainId . '-' . $eventInfo->serverId . '-' . $mariaDbGtidDTO->mariaDbGtid,
                $mariaDbGtidDTO->flag
            );

            return $mariaDbGtidDTO;
        }

        // the checkpoint moves before the event ending the transaction is dispatched, so its handler can save it
        if ($eventInfo->type === ConstEventType::XID_EVENT->value) {
            $this->checkpointTracker->commit($eventInfo->binLogCurrent, $eventInfo->pos);

            return $this->ignoreEvent($eventInfo->type)
                ? null
                : (new XidEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeXidDTO();
        }

        if ($eventInfo->type === ConstEventType::XA_PREPARE_LOG_EVENT->value) {
            $this->checkpointTracker->commit($eventInfo->binLogCurrent, $eventInfo->pos);

            return null;
        }

        if ($eventInfo->type === ConstEventType::QUERY_EVENT->value) {
            $queryDTO = $this->filterDummyMariaDbEvents((new QueryEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeQueryDTO());
            if ($queryDTO !== null) {
                $this->checkpointTracker->query($eventInfo->binLogCurrent, $queryDTO->query, $eventInfo->pos);
            }

            return $queryDTO;
        }

        // decoded like any other events, so the ignore and table filters apply to what is inside
        if ($eventInfo->type === ConstEventType::TRANSACTION_PAYLOAD_EVENT->value
            && !$this->config->isEventIgnored($eventInfo->type)
            && $this->payloadDecoder->isSupported()
        ) {
            $this->consumeTransactionPayload($eventInfo, $binaryDataReader);

            return null;
        }

        // before the ignore check: whether one matters depends on the events it stands for, not only on its own type
        $counterparts = $this->decodedCounterparts($eventInfo->type);
        if ($counterparts !== []) {
            $this->handleUndecodableEvent($eventInfo, $binaryDataReader, $counterparts);

            return null;
        }

        // check for ignore and permitted events
        if ($this->ignoreEvent($eventInfo->type)) {
            return null;
        }

        if (in_array($eventInfo->type, [ConstEventType::UPDATE_ROWS_EVENT_V1->value, ConstEventType::UPDATE_ROWS_EVENT_V2->value], true)) {
            return $this->rowEventFactory->makeRowEvent($binaryDataReader, $eventInfo)
                ->makeUpdateRowsDTO();
        }

        if ($eventInfo->type === ConstEventType::PARTIAL_UPDATE_ROWS_EVENT->value) {
            return $this->rowEventFactory->makeRowEvent($binaryDataReader, $eventInfo)
                ->makePartialUpdateRowsDTO();
        }

        if (in_array($eventInfo->type, [ConstEventType::WRITE_ROWS_EVENT_V1->value, ConstEventType::WRITE_ROWS_EVENT_V2->value], true)) {
            return $this->rowEventFactory->makeRowEvent($binaryDataReader, $eventInfo)
                ->makeWriteRowsDTO();
        }

        if (in_array($eventInfo->type, [ConstEventType::DELETE_ROWS_EVENT_V1->value, ConstEventType::DELETE_ROWS_EVENT_V2->value], true)) {
            return $this->rowEventFactory->makeRowEvent($binaryDataReader, $eventInfo)
                ->makeDeleteRowsDTO();
        }

        // The Rows Query Log Event will be triggered with enabled MySQL Config `binlog_rows_query_log_events`
        if ($eventInfo->type === ConstEventType::ROWS_QUERY_LOG_EVENT->value) {
            return (new RowsQueryEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeRowsQueryDTO();
        }

        if ($eventInfo->type === ConstEventType::FORMAT_DESCRIPTION_EVENT->value) {
            return new FormatDescriptionEventDTO($eventInfo);
        }

        return null;
    }

    private function consumeTransactionPayload(EventInfo $payload, BinaryDataReader $binaryDataReader): void
    {
        foreach ($this->payloadDecoder->decode($binaryDataReader->read($payload->getSizeNoHeader())) as $event) {
            // the leading byte stands for the OK byte of a packet, which event decoding accounts for
            $reader = new BinaryDataReader(chr(0) . $event);
            $reader->readUInt8();
            $eventInfo = $this->createEventInfo($reader, $payload);

            $this->dispatch($this->makeEvent($eventInfo, $reader));
        }
    }

    /**
     * @return list<ConstEventType> for an event that cannot be decoded, the events its content would arrive as;
     *     empty for any other event
     */
    private function decodedCounterparts(int $type): array
    {
        return match (ConstEventType::tryFrom($type)) {
            ConstEventType::TRANSACTION_PAYLOAD_EVENT => [
                ConstEventType::WRITE_ROWS_EVENT_V2,
                ConstEventType::UPDATE_ROWS_EVENT_V2,
                ConstEventType::DELETE_ROWS_EVENT_V2,
            ],
            ConstEventType::MARIA_QUERY_COMPRESSED_EVENT => [ConstEventType::QUERY_EVENT],
            ConstEventType::MARIA_WRITE_ROWS_COMPRESSED_EVENT_V1 => [ConstEventType::WRITE_ROWS_EVENT_V1],
            ConstEventType::MARIA_UPDATE_ROWS_COMPRESSED_EVENT_V1 => [ConstEventType::UPDATE_ROWS_EVENT_V1],
            ConstEventType::MARIA_DELETE_ROWS_COMPRESSED_EVENT_V1 => [ConstEventType::DELETE_ROWS_EVENT_V1],
            ConstEventType::MARIA_WRITE_ROWS_COMPRESSED_EVENT => [ConstEventType::WRITE_ROWS_EVENT_V2],
            ConstEventType::MARIA_UPDATE_ROWS_COMPRESSED_EVENT => [ConstEventType::UPDATE_ROWS_EVENT_V2],
            ConstEventType::MARIA_DELETE_ROWS_COMPRESSED_EVENT => [ConstEventType::DELETE_ROWS_EVENT_V2],
            default => [],
        };
    }

    /**
     * @param list<ConstEventType> $counterparts
     */
    private function handleUndecodableEvent(EventInfo $eventInfo, BinaryDataReader $binaryDataReader, array $counterparts): void
    {
        $wanted = !$this->config->isEventIgnored($eventInfo->type)
            && array_filter($counterparts, fn (ConstEventType $type): bool => $this->config->checkEvent($type->value)) !== [];

        $isPayload = $eventInfo->type === ConstEventType::TRANSACTION_PAYLOAD_EVENT->value;
        $isCompressedQuery = $eventInfo->type === ConstEventType::MARIA_QUERY_COMPRESSED_EVENT->value;
        // a rows event starts with its table id; a payload hides its tables, a query has none
        $hasTableId = !$isPayload && !$isCompressedQuery;

        if ($wanted
            && !($hasTableId && $this->rowEventFactory->makeRowEvent($binaryDataReader, $eventInfo)->belongsToFilteredTable())
        ) {
            UndecodableEventException::throwUnlessSkipped(
                $this->config,
                $this->logger,
                $eventInfo,
                $isPayload
                    ? 'install ext-zstd to decode compressed transactions'
                    : 'this library cannot decode it'
            );
        }

        // passed over: the checkpoint still has to follow the transactions
        if ($isPayload) {
            $this->checkpointTracker->commit($eventInfo->binLogCurrent, $eventInfo->pos);
        } elseif ($isCompressedQuery) {
            $this->checkpointTracker->statement($eventInfo->binLogCurrent, $eventInfo->pos);
        }
    }

    /**
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_replication_binlog_event.html#sect_protocol_replication_binlog_event_header
     */
    private function createEventInfo(BinaryDataReader $binaryDataReader, ?EventInfo $payload = null): EventInfo
    {
        // timestamp, server id, event size and next-event position are all unsigned 32-bit fields
        $timestamp = $binaryDataReader->readUInt32();
        $type = $binaryDataReader->readUInt8();
        $serverId = $binaryDataReader->readUInt32();
        $size = $binaryDataReader->readUInt32();
        $position = (string)$binaryDataReader->readUInt32();

        // an event inside a transaction payload has no checksum and no position of its own: it ends where the
        // payload ends, which is also where the checkpoint belongs once the transaction is complete
        return new EventInfo(
            $timestamp,
            $type,
            $serverId,
            $size,
            $payload === null ? $position : $payload->pos,
            $binaryDataReader->readUInt16(),
            $payload === null && $this->binLogSocketConnect->getCheckSum(),
            $this->binLogSocketConnect->getBinLogCurrent()
        );
    }

    private function filterDummyMariaDbEvents(QueryDTO $queryDTO): ?QueryDTO
    {
        if ($this->binLogServerInfo->isMariaDb() && str_contains($queryDTO->query, self::MARIADB_DUMMY_QUERY)) {
            return null;
        }

        return $queryDTO;
    }

    private function dispatch(?EventDTO $eventDTO): void
    {
        if ($eventDTO !== null) {
            if ($this->ignoreEvent($eventDTO->getEventInfo()->type)) {
                return;
            }
            $this->eventDispatcher->dispatch($eventDTO, $eventDTO->getType());
        }
    }

    private function ignoreEvent(int $type): bool
    {
        // a partial JSON update is an update: whoever asks for updates gets it, unless it is ignored by name
        if ($type === ConstEventType::PARTIAL_UPDATE_ROWS_EVENT->value) {
            return $this->config->isEventIgnored($type)
                || $this->config->isEventIgnored(ConstEventType::UPDATE_ROWS_EVENT_V2->value)
                || !($this->config->checkEvent($type) || $this->config->checkEvent(ConstEventType::UPDATE_ROWS_EVENT_V2->value));
        }

        return !$this->config->checkEvent($type);
    }
}
