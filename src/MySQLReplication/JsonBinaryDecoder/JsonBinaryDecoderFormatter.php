<?php

declare(strict_types=1);

namespace MySQLReplication\JsonBinaryDecoder;

class JsonBinaryDecoderFormatter
{
    public string $jsonString = '';

    public function formatValueBool(bool $bool): void
    {
        $this->jsonString .= var_export($bool, true);
    }

    public function formatValueNumeric(int|string|null|float|bool $val): void
    {
        $this->jsonString .= $val;
    }

    public function formatValue(int|string|null|float|bool $val): void
    {
        $this->jsonString .= self::encodeString((string)$val);
    }

    public function formatEndObject(): void
    {
        $this->jsonString .= '}';
    }

    public function formatBeginArray(): void
    {
        $this->jsonString .= '[';
    }

    public function formatEndArray(): void
    {
        $this->jsonString .= ']';
    }

    public function formatBeginObject(): void
    {
        $this->jsonString .= '{';
    }

    public function formatNextEntry(): void
    {
        $this->jsonString .= ',';
    }

    public function formatName(string $name): void
    {
        $this->jsonString .= self::encodeString($name) . ':';
    }

    public function formatValueNull(): void
    {
        $this->jsonString .= 'null';
    }

    public function getJsonString(): string
    {
        return $this->jsonString;
    }

    /**
     * A quoted and escaped JSON string; characters outside ASCII stay as they are.
     */
    private static function encodeString(string $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }
}
