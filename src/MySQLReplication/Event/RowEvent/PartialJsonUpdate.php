<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use JsonSerializable;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderService;

/**
 * The edits made to a JSON document, in the order they apply.
 */
readonly class PartialJsonUpdate implements JsonSerializable
{
    /**
     * @param list<JsonDiff> $diffs
     */
    public function __construct(
        public array $diffs
    ) {
    }

    /**
     * @see Json_diff_vector::read_binary() in MySQL's sql/json_diff.cc
     */
    public static function fromBinary(string $data): self
    {
        $reader = new BinaryDataReader($data);
        $diffs = [];
        while ($reader->getBinaryDataLength() > 0) {
            $operation = JsonDiffOperation::from($reader->readUInt8());
            $path = $reader->readCodedBinaryString();
            $value = $operation === JsonDiffOperation::REMOVE
                ? null
                : JsonBinaryDecoderService::makeJsonBinaryDecoder($reader->readCodedBinaryString())->parseToString();
            $diffs[] = new JsonDiff($operation, $path, $value);
        }

        return new self($diffs);
    }

    public function jsonSerialize(): array
    {
        return $this->diffs;
    }
}
