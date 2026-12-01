<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace MySQLReplication\Tests\Integration;

use MySQLReplication\Event\DTO\WriteRowsDTO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A decoded JSON column must mean the same as what the server returns for it, types included.
 */
class JsonTypesTest extends BaseCase
{
    public static function documents(): array
    {
        $numbers = '1, -1, 32767, 100000, -100000, 4294967296, -9223372036854775808, 18446744073709551615,'
            . ' 1.5, -0.25, 2.0E0, 1.0E300, true, false, null, "123", "1.5", "true", "null"';

        return [
            'numbers in a small array' => ['[' . $numbers . ']'],
            'numbers in an object' => ['{"a": 100000, "b": 1.5, "c": {"d": [4294967296, 3.0E0]}, "e": "100000"}'],
            'numbers in a large document' => ['{"pad": "' . str_repeat('x', 70000) . '", "n": [' . $numbers . ']}'],
            'integer document' => ['5'],
            'large integer document' => ['18446744073709551615'],
            'double document' => ['2.0E0'],
            'null document' => ['null'],
            'true document' => ['true'],
            'string document that looks like a number' => ['"5"'],
            'keys that need escaping' => ['{"a\"b": 1, "c\\\\d": 2, "e\nf": 3, "g/h": 4, "zażółć": 5, "\u0001": 6, "": 7}'],
            'strings that need escaping' => ['["a\"b", "c\\\\d", "e\nf", "g/h", "zażółć", "\u0001\u001f", ""]'],
        ];
    }

    #[DataProvider('documents')]
    public function testShouldDecodeJsonLikeTheServer(string $document): void
    {
        if ($this->mySQLReplicationFactory?->getServerInfo()->isMariaDb() || $this->checkForVersion(5.7)) {
            self::markTestSkipped('Binary JSON is MySQL 5.7+ only');
        }

        /** @var WriteRowsDTO $event */
        $event = $this->createAndInsertValue(
            'CREATE TABLE test (j JSON)',
            'INSERT INTO test VALUES (' . $this->connection->quote($document) . ')'
        );

        self::assertSame(
            $this->decode((string)$this->connection->fetchOne('SELECT j FROM test')),
            $this->decode((string)$event->values[0]['j'])
        );
    }

    private function decode(string $json): mixed
    {
        $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        // MySQL 5.7 prints a double without a fraction as an integer ("2"), though the document holds a double
        $dropsZeroFraction = $this->checkForVersion(8.0);

        // objects as arrays with sorted keys: assertSame() then compares types, not instances or key order
        $normalise = static function (mixed $value) use (&$normalise, $dropsZeroFraction): mixed {
            if ($dropsZeroFraction && is_float($value) && abs($value) < PHP_INT_MAX && floor($value) === $value) {
                return (int)$value;
            }
            if (is_object($value)) {
                $value = (array)$value;
                ksort($value, SORT_STRING);
            }

            return is_array($value) ? array_map($normalise, $value) : $value;
        };

        return $normalise($value);
    }
}
