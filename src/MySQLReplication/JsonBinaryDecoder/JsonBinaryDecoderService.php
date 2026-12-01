<?php

declare(strict_types=1);

namespace MySQLReplication\JsonBinaryDecoder;

use InvalidArgumentException;
use LengthException;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinaryDataReader\DecimalDecoder;
use MySQLReplication\Definitions\ConstFieldType;

/**
 * @see https://github.com/mysql/mysql-server/blob/5.7/sql/json_binary.cc
 * @see https://github.com/mysql/mysql-server/blob/8.0/sql/json_binary.cc
 * @see https://github.com/shyiko/mysql-binlog-connector-java/blob/master/src/main/java/com/github/shyiko/mysql/binlog/event/deserialization/json/JsonBinary.java
 */
readonly class JsonBinaryDecoderService
{
    public const SMALL_OBJECT = 0;

    public const LARGE_OBJECT = 1;

    public const SMALL_ARRAY = 2;

    public const LARGE_ARRAY = 3;

    public const LITERAL = 4;

    public const INT16 = 5;

    public const UINT16 = 6;

    public const INT32 = 7;

    public const UINT32 = 8;

    public const INT64 = 9;

    public const UINT64 = 10;

    public const DOUBLE = 11;

    public const STRING = 12;

    /**
     * A value of a MySQL type JSON has no form for: field type, length, then the type's binary value.
     */
    public const OPAQUE = 15;

    public const LITERAL_NULL = 0;

    public const LITERAL_TRUE = 1;

    public const LITERAL_FALSE = 2;

    public const SMALL_OFFSET_SIZE = 2;

    public const LARGE_OFFSET_SIZE = 4;

    public const KEY_ENTRY_SIZE_SMALL = 2 + self::SMALL_OFFSET_SIZE;

    public const KEY_ENTRY_SIZE_LARGE = 2 + self::LARGE_OFFSET_SIZE;

    public const VALUE_ENTRY_SIZE_SMALL = 1 + self::SMALL_OFFSET_SIZE;

    public const VALUE_ENTRY_SIZE_LARGE = 1 + self::LARGE_OFFSET_SIZE;

    public const OBJECT = 1;

    public const ARRAY = 2;

    public const SCALAR = 3;

    private int $dataLength;

    public function __construct(
        private BinaryDataReader $binaryDataReader,
        private JsonBinaryDecoderFormatter $jsonBinaryDecoderFormatter
    ) {
        $this->dataLength = $this->binaryDataReader->getBinaryDataLength();
    }

    public static function makeJsonBinaryDecoder(string $data): self
    {
        return new self(new BinaryDataReader($data), new JsonBinaryDecoderFormatter());
    }

    public function parseToString(): string
    {
        // Sometimes, we can insert a NULL JSON even we set the JSON field as NOT NULL.
        // If we meet this case, we can return a 'null' value.
        if ($this->binaryDataReader->getBinaryDataLength() === 0) {
            return 'null';
        }
        $this->parseJson($this->binaryDataReader->readUInt8());

        return $this->jsonBinaryDecoderFormatter->getJsonString();
    }

    private function parseJson(int $type): void
    {
        $results = [];
        if ($type === self::SMALL_OBJECT) {
            $results[self::OBJECT] = $this->parseArrayOrObject(self::OBJECT, self::SMALL_OFFSET_SIZE);
        } elseif ($type === self::LARGE_OBJECT) {
            $results[self::OBJECT] = $this->parseArrayOrObject(self::OBJECT, self::LARGE_OFFSET_SIZE);
        } elseif ($type === self::SMALL_ARRAY) {
            $results[self::ARRAY] = $this->parseArrayOrObject(self::ARRAY, self::SMALL_OFFSET_SIZE);
        } elseif ($type === self::LARGE_ARRAY) {
            $results[self::ARRAY] = $this->parseArrayOrObject(self::ARRAY, self::LARGE_OFFSET_SIZE);
        } else {
            $results[self::SCALAR][] = [
                'name' => null,
                'value' => $this->parseScalar($type),
            ];
        }

        $this->parseToJson($results);
    }

    private function parseToJson(array $results): void
    {
        foreach ($results as $dataType => $entities) {
            if ($dataType === self::OBJECT) {
                $this->jsonBinaryDecoderFormatter->formatBeginObject();
            } elseif ($dataType === self::ARRAY) {
                $this->jsonBinaryDecoderFormatter->formatBeginArray();
            }

            foreach ($entities as $i => $entity) {
                if ($dataType === self::SCALAR) {
                    $this->formatScalar($entity['value']);
                    continue;
                }

                if ($i !== 0) {
                    $this->jsonBinaryDecoderFormatter->formatNextEntry();
                }

                if ($entity['name'] !== null) {
                    $this->jsonBinaryDecoderFormatter->formatName($entity['name']);
                }
                $this->assignValues($entity['value']);
            }

            if ($dataType === self::OBJECT) {
                $this->jsonBinaryDecoderFormatter->formatEndObject();
            } elseif ($dataType === self::ARRAY) {
                $this->jsonBinaryDecoderFormatter->formatEndArray();
            }
        }
    }

    private function parseArrayOrObject(int $type, int $intSize): array
    {
        $containerStart = $this->binaryDataReader->getReadBytes();
        $large = $intSize === self::LARGE_OFFSET_SIZE;
        $offsetSize = self::offsetSize($large);
        if ($this->dataLength < 2 * $offsetSize) {
            throw new InvalidArgumentException('Document is not long enough to contain the two length fields');
        }

        // $intSize is always 2 or 4 (small/large offset), never the 8-byte case
        $elementCount = (int) $this->binaryDataReader->readUIntBySize($intSize);
        $bytes = (int) $this->binaryDataReader->readUIntBySize($intSize);

        if ($bytes > $this->dataLength) {
            throw new InvalidArgumentException('The value can\'t have more bytes than what\'s available in the data buffer.');
        }

        $keyEntrySize = self::keyEntrySize($large);
        $valueEntrySize = self::valueEntrySize($large);

        $headerSize = 2 * $offsetSize;

        if ($type === self::OBJECT) {
            $headerSize += $elementCount * $keyEntrySize;
        }
        $headerSize += $elementCount * $valueEntrySize;

        if ($headerSize > $bytes) {
            throw new InvalidArgumentException('Header is larger than the full size of the value.');
        }

        $keyLengths = [];
        if ($type === self::OBJECT) {
            // Read each key-entry, consisting of the offset and length of each key ...
            for ($i = 0; $i !== $elementCount; ++$i) {
                $keyOffset = (int) $this->binaryDataReader->readUIntBySize($intSize);
                $keyLengths[$i] = $this->binaryDataReader->readUInt16();
                if ($keyOffset < $headerSize) {
                    throw new InvalidArgumentException('Invalid key offset');
                }
            }
        }

        $entries = [];
        for ($i = 0; $i !== $elementCount; ++$i) {
            $entries[$i] = $this->getOffsetOrInLinedValue($bytes, $intSize, $valueEntrySize, $containerStart);
        }

        $keys = [];
        if ($type === self::OBJECT) {
            for ($i = 0; $i !== $elementCount; ++$i) {
                $keys[$i] = $this->binaryDataReader->read($keyLengths[$i]);
            }
        }

        $results = [];
        for ($i = 0; $i !== $elementCount; ++$i) {
            $results[] = [
                'name' => $keys[$i] ?? null,
                'value' => $entries[$i],
            ];
        }

        return $results;
    }

    private static function offsetSize(bool $large): int
    {
        return $large ? self::LARGE_OFFSET_SIZE : self::SMALL_OFFSET_SIZE;
    }

    private static function keyEntrySize(bool $large): int
    {
        return $large ? self::KEY_ENTRY_SIZE_LARGE : self::KEY_ENTRY_SIZE_SMALL;
    }

    private static function valueEntrySize(bool $large): int
    {
        return $large ? self::VALUE_ENTRY_SIZE_LARGE : self::VALUE_ENTRY_SIZE_SMALL;
    }

    private function getOffsetOrInLinedValue(int $bytes, int $intSize, int $valueEntrySize, int $containerStart): JsonBinaryDecoderValue
    {
        $type = $this->binaryDataReader->readUInt8();

        if (self::isInLinedType($type, $intSize)) {
            $start = $this->binaryDataReader->getReadBytes();
            $scalar = $this->parseScalar($type);

            // Value entries are fixed width (1 type byte + 2 bytes small / 4 bytes large) even when
            // the inlined value is shorter, e.g. a literal or an int16 in a large (> 64 KiB)
            // document. Skip the rest of the slot so the next entry is read from its own start.
            $slack = $valueEntrySize - 1 - ($this->binaryDataReader->getReadBytes() - $start);
            if ($slack > 0) {
                $this->binaryDataReader->read($slack);
            }

            return $scalar;
        }

        $offset = (int) $this->binaryDataReader->readUIntBySize($intSize);
        if ($offset > $bytes) {
            throw new LengthException('The offset for the value in the JSON binary document is ' . $offset . ', which is larger than the binary form of the JSON document (' . $bytes . ' bytes)');
        }

        return new JsonBinaryDecoderValue(false, null, $type, $offset, $containerStart);
    }

    private static function isInLinedType(int $type, int $intSize): bool
    {
        return match ($type) {
            self::LITERAL, self::INT16, self::UINT16 => true,
            self::INT32, self::UINT32 => $intSize === self::LARGE_OFFSET_SIZE,
            default => false,
        };
    }

    private function parseScalar(int $type): JsonBinaryDecoderValue
    {
        if ($type === self::LITERAL) {
            $data = $this->readLiteral();
        } elseif ($type === self::INT16) {
            $data = $this->binaryDataReader->readInt16();
        } elseif ($type === self::INT32) {
            $data = ($this->binaryDataReader->readInt32());
        } elseif ($type === self::INT64) {
            $data = $this->binaryDataReader->readInt64();
        } elseif ($type === self::UINT16) {
            $data = ($this->binaryDataReader->readUInt16());
        } elseif ($type === self::UINT32) {
            $data = ($this->binaryDataReader->readUInt32());
        } elseif ($type === self::UINT64) {
            $data = ($this->binaryDataReader->readUInt64());
        } elseif ($type === self::DOUBLE) {
            $data = ($this->binaryDataReader->readDouble());
        } elseif ($type === self::STRING) {
            $data = ($this->binaryDataReader->read($this->readVariableInt()));
        } elseif ($type === self::OPAQUE) {
            $data = $this->readOpaque();
        } else {
            throw new JsonBinaryDecoderException(JsonBinaryDecoderException::UNKNOWN_JSON_TYPE_MESSAGE . $type, JsonBinaryDecoderException::UNKNOWN_JSON_TYPE_CODE);
        }

        return new JsonBinaryDecoderValue(true, $data, $type);
    }

    /**
     * Rendered as the server renders it, always as a string, which keeps the precision of DECIMAL.
     */
    private function readOpaque(): string
    {
        $fieldType = $this->binaryDataReader->readUInt8();
        $value = $this->binaryDataReader->read($this->readVariableInt());

        return match ($fieldType) {
            ConstFieldType::NEWDECIMAL, ConstFieldType::DECIMAL => self::opaqueDecimal($value),
            ConstFieldType::DATE => substr(self::opaqueDateTime($value), 0, 10),
            ConstFieldType::DATETIME, ConstFieldType::TIMESTAMP => self::opaqueDateTime($value),
            ConstFieldType::TIME => self::opaqueTime($value),
            // raw bytes would not be valid inside a JSON string
            default => 'base64:type' . $fieldType . ':' . base64_encode($value),
        };
    }

    private static function opaqueDecimal(string $value): string
    {
        // precision and scale, then the value as a DECIMAL column stores it
        return DecimalDecoder::decode(new BinaryDataReader(substr($value, 2)), ord($value[0]), ord($value[1]));
    }

    private static function opaqueDateTime(string $value): string
    {
        [, $integer, $microseconds] = self::unpackTemporal($value);
        $date = $integer >> 17;
        $yearMonth = $date >> 5;
        $time = $integer % (1 << 17);

        return sprintf('%04d-%02d-%02d ', intdiv($yearMonth, 13), $yearMonth % 13, $date % (1 << 5))
            . self::formatTime($time >> 12, $time, $microseconds);
    }

    private static function opaqueTime(string $value): string
    {
        [$sign, $integer, $microseconds] = self::unpackTemporal($value);

        return $sign . self::formatTime(($integer >> 12) % (1 << 10), $integer, $microseconds);
    }

    /**
     * Temporal values are 8 bytes: (integer part << 24) + microseconds, negated as a whole for negative times.
     *
     * @return array{string, int, int} sign, integer part, microseconds
     *
     * @see TIME_from_longlong_datetime_packed() in MySQL's mysys/my_time.cc
     */
    private static function unpackTemporal(string $value): array
    {
        $signed = (int)BinaryDataReader::unpack('P', $value)[1];
        $packed = abs($signed);

        return [$signed < 0 ? '-' : '', $packed >> 24, $packed % (1 << 24)];
    }

    /**
     * @param int $integer holds minutes and seconds in its low 12 bits
     */
    private static function formatTime(int $hour, int $integer, int $microseconds): string
    {
        return sprintf('%02d:%02d:%02d.%06d', $hour, ($integer >> 6) % (1 << 6), $integer % (1 << 6), $microseconds);
    }

    private function readLiteral(): ?bool
    {
        $literal = ord($this->binaryDataReader->read(BinaryDataReader::UNSIGNED_SHORT_LENGTH)[0]);
        if ($literal === self::LITERAL_NULL) {
            return null;
        }
        if ($literal === self::LITERAL_TRUE) {
            return true;
        }
        if ($literal === self::LITERAL_FALSE) {
            return false;
        }

        return null;
    }

    private function readVariableInt(): int
    {
        $maxBytes = min($this->binaryDataReader->getBinaryDataLength(), 5);
        $len = 0;
        for ($i = 0; $i < $maxBytes; ++$i) {
            $size = $this->binaryDataReader->readUInt8();
            // Get the next 7 bits of the length.
            $len |= ($size & 0x7f) << (7 * $i);
            if (($size & 0x80) === 0) {
                // This was the last byte. Return successfully.
                return $len;
            }
        }

        return $len;
    }

    private function assignValues(JsonBinaryDecoderValue $jsonBinaryDecoderValue): void
    {
        if ($jsonBinaryDecoderValue->isResolved === false) {
            $this->ensureOffset($jsonBinaryDecoderValue->containerStart, $jsonBinaryDecoderValue->offset);
            $this->parseJson($jsonBinaryDecoderValue->type);
        } else {
            $this->formatScalar($jsonBinaryDecoderValue);
        }
    }

    /**
     * The JSON type of the binary value, not the PHP type it was read as, decides about quoting: a large integer
     * is read as a string but is a number, and the string "5" is not.
     */
    private function formatScalar(JsonBinaryDecoderValue $jsonBinaryDecoderValue): void
    {
        $value = $jsonBinaryDecoderValue->value;
        $text = is_scalar($value) ? (string)$value : '';

        if ($value === null) {
            $this->jsonBinaryDecoderFormatter->formatValueNull();
        } elseif (is_bool($value)) {
            $this->jsonBinaryDecoderFormatter->formatValueBool($value);
        } elseif ($jsonBinaryDecoderValue->type === self::DOUBLE) {
            // keeps 2.0 a floating point number
            $this->jsonBinaryDecoderFormatter->formatValueNumeric(json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        } elseif ($jsonBinaryDecoderValue->type >= self::INT16 && $jsonBinaryDecoderValue->type <= self::UINT64) {
            $this->jsonBinaryDecoderFormatter->formatValueNumeric($text);
        } else {
            $this->jsonBinaryDecoderFormatter->formatValue($text);
        }
    }

    private function ensureOffset(int $containerStart, ?int $offset): void
    {
        if ($offset === null) {
            return;
        }
        $targetAbsolute = $containerStart + $offset;
        $pos = $this->binaryDataReader->getReadBytes();
        if ($pos < $targetAbsolute) {
            $this->binaryDataReader->advance($targetAbsolute - $pos);
        }
    }
}
