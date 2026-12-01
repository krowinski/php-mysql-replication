<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Event;

use MySQLReplication\Event\TransactionPayloadDecoder;
use MySQLReplication\Exception\MySQLReplicationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class TransactionPayloadDecoderTest extends TestCase
{
    public function testShouldSplitAnUncompressedPayloadIntoEvents(): void
    {
        $first = $this->event('abc');
        $second = $this->event('defgh');

        self::assertSame(
            [$first, $second],
            iterator_to_array((new TransactionPayloadDecoder())->decode($this->body(255, $first . $second)), false)
        );
    }

    public static function corruptPayloads(): array
    {
        return [
            'unknown compression' => [7, 'data', 'Unknown transaction payload compression type 7'],
            'inner event larger than the payload' => [255, str_repeat("\x00", 9) . pack('V', 100) . 'xx', 'invalid inner event size'],
            'inner event of size zero' => [255, str_repeat("\x00", 19), 'invalid inner event size'],
        ];
    }

    #[DataProvider('corruptPayloads')]
    public function testShouldRejectACorruptPayload(int $compression, string $payload, string $message): void
    {
        $this->expectException(MySQLReplicationException::class);
        $this->expectExceptionMessage($message);

        iterator_to_array((new TransactionPayloadDecoder())->decode($this->body($compression, $payload)), false);
    }

    #[RequiresPhpExtension('zstd')]
    public function testShouldRejectDataThatIsNotZstd(): void
    {
        $this->expectException(MySQLReplicationException::class);
        $this->expectExceptionMessage('zstd decompression failed');

        // the extension also raises a warning
        set_error_handler(static fn (): bool => true);
        try {
            iterator_to_array((new TransactionPayloadDecoder())->decode($this->body(0, 'not compressed')), false);
        } finally {
            restore_error_handler();
        }
    }

    private function event(string $body): string
    {
        return str_repeat("\x00", 9) . pack('V', 19 + strlen($body)) . str_repeat("\x00", 6) . $body;
    }

    private function body(int $compression, string $payload): string
    {
        // header field 2 (compression type) as a length-encoded integer, then the end mark
        $value = $compression < 251 ? chr($compression) : "\xfc" . pack('v', $compression);

        return chr(2) . chr(strlen($value)) . $value . chr(0) . $payload;
    }
}
