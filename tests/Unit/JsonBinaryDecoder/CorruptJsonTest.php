<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\JsonBinaryDecoder;

use InvalidArgumentException;
use LengthException;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CorruptJsonTest extends TestCase
{
    public static function corruptDocuments(): array
    {
        $object = chr(JsonBinaryDecoderService::SMALL_OBJECT);
        $array = chr(JsonBinaryDecoderService::SMALL_ARRAY);

        return [
            'too short for its two length fields' => [$array . 'x', InvalidArgumentException::class, 'two length fields'],
            'claims more bytes than there are' => [$array . pack('vv', 0, 500), InvalidArgumentException::class, 'more bytes'],
            'header larger than the value' => [$array . pack('vv', 3, 4), InvalidArgumentException::class, 'Header is larger'],
            'key offset inside the header' => [
                $object . pack('vvvvCv', 1, 12, 0, 1, JsonBinaryDecoderService::INT16, 1) . 'k',
                InvalidArgumentException::class,
                'Invalid key offset',
            ],
            'value offset past the end' => [
                $array . pack('vvCv', 1, 7, JsonBinaryDecoderService::STRING, 100),
                LengthException::class,
                'larger than the binary form',
            ],
        ];
    }

    #[DataProvider('corruptDocuments')]
    public function testShouldRejectACorruptDocument(string $binary, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        JsonBinaryDecoderService::makeJsonBinaryDecoder($binary)->parseToString();
    }

    public function testShouldTreatAnUnknownLiteralAsNull(): void
    {
        self::assertSame(
            'null',
            JsonBinaryDecoderService::makeJsonBinaryDecoder(chr(JsonBinaryDecoderService::LITERAL) . "\x09\x00")->parseToString()
        );
    }

    public function testShouldStopReadingALengthAfterFiveBytes(): void
    {
        // every byte says "more follows"; the string then holds only what is left of the document
        self::assertSame(
            '"x"',
            JsonBinaryDecoderService::makeJsonBinaryDecoder(chr(JsonBinaryDecoderService::STRING) . str_repeat("\xff", 5) . 'x')
                ->parseToString()
        );
    }
}
