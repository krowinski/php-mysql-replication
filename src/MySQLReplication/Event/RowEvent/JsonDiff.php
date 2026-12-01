<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use JsonSerializable;

readonly class JsonDiff implements JsonSerializable
{
    /**
     * @param string $path MySQL JSON path, e.g. $.tags[1]
     * @param string|null $value the new value as JSON text, null for REMOVE
     */
    public function __construct(
        public JsonDiffOperation $operation,
        public string $path,
        public ?string $value
    ) {
    }

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
