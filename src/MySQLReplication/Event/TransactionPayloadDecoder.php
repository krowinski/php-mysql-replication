<?php

declare(strict_types=1);

namespace MySQLReplication\Event;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Exception\MySQLReplicationException;

/**
 * Unpacks a TRANSACTION_PAYLOAD_EVENT (binlog_transaction_compression): a list of (type, length, value) header
 * fields ended by type 0, then the events of the transaction, compressed together.
 *
 * @see https://github.com/mysql/mysql-server/blob/8.0/libbinlogevents/src/codecs/binary.cpp
 */
class TransactionPayloadDecoder
{
    private const HEADER_END = 0;
    private const FIELD_COMPRESSION_TYPE = 2;
    private const COMPRESSION_ZSTD = 0;
    private const COMPRESSION_NONE = 255;
    private const EVENT_SIZE_OFFSET = 9;

    /**
     * ext-zstd is optional: only servers with compression turned on need it.
     */
    public function isSupported(): bool
    {
        return function_exists('zstd_uncompress');
    }

    /**
     * @return iterable<string> the events as they would appear in the binlog, header included, without checksum
     */
    public function decode(string $body): iterable
    {
        $reader = new BinaryDataReader($body);
        $compression = self::COMPRESSION_ZSTD;
        while (($field = (int)$reader->readCodedBinary()) !== self::HEADER_END) {
            $value = $reader->readCodedBinaryString();
            if ($field === self::FIELD_COMPRESSION_TYPE) {
                $compression = (int)(new BinaryDataReader($value))->readCodedBinary();
            }
        }

        $payload = $reader->getBinaryData();
        // a generator keeps its locals alive until the last event: hold only the decompressed copy
        unset($body, $reader);
        $events = $this->decompress($payload, $compression);
        unset($payload);

        $length = strlen($events);
        for ($offset = 0; $offset < $length; $offset += $size) {
            $size = BinaryDataReader::unpack('V', substr($events, $offset + self::EVENT_SIZE_OFFSET, 4))[1];
            if ($size <= 0 || $offset + $size > $length) {
                throw new MySQLReplicationException('Corrupt transaction payload: invalid inner event size');
            }

            yield substr($events, $offset, $size);
        }
    }

    private function decompress(string $payload, int $compression): string
    {
        if ($compression === self::COMPRESSION_NONE) {
            return $payload;
        }
        if ($compression !== self::COMPRESSION_ZSTD) {
            throw new MySQLReplicationException('Unknown transaction payload compression type ' . $compression);
        }

        $events = zstd_uncompress($payload);
        if ($events === false) {
            throw new MySQLReplicationException('Corrupt transaction payload: zstd decompression failed');
        }

        return $events;
    }
}
