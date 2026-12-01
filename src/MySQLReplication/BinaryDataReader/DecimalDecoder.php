<?php

declare(strict_types=1);

namespace MySQLReplication\BinaryDataReader;

/**
 * MySQL's binary DECIMAL format, used by DECIMAL columns and by DECIMAL values inside binary JSON.
 */
class DecimalDecoder
{
    private const COMPRESSED_BYTES = [0, 1, 1, 2, 2, 3, 3, 4, 4, 4];

    public static function decode(BinaryDataReader $binaryDataReader, int $precision, int $decimals): string
    {
        $digitsPerInteger = 9;
        $compressedBytes = self::COMPRESSED_BYTES;
        $integral = $precision - $decimals;
        $unCompIntegral = (int)($integral / $digitsPerInteger);
        $unCompFractional = (int)($decimals / $digitsPerInteger);
        $compIntegral = $integral - ($unCompIntegral * $digitsPerInteger);
        $compFractional = $decimals - ($unCompFractional * $digitsPerInteger);

        $value = $binaryDataReader->readUInt8();
        if (0 !== ($value & 0x80)) {
            $mask = 0;
            $res = '';
        } else {
            $mask = -1;
            $res = '-';
        }
        $binaryDataReader->unread(pack('C', $value ^ 0x80));

        $size = $compressedBytes[$compIntegral];
        if ($size > 0) {
            $value = $binaryDataReader->readIntBeBySize($size) ^ $mask;
            $res .= $value;
        }

        for ($i = 0; $i < $unCompIntegral; ++$i) {
            $value = $binaryDataReader->readInt32Be() ^ $mask;
            $res .= sprintf('%09d', $value);
        }

        $res .= '.';

        for ($i = 0; $i < $unCompFractional; ++$i) {
            $value = $binaryDataReader->readInt32Be() ^ $mask;
            $res .= sprintf('%09d', $value);
        }

        $size = $compressedBytes[$compFractional];
        if ($size > 0) {
            $value = $binaryDataReader->readIntBeBySize($size) ^ $mask;
            $res .= sprintf('%0' . $compFractional . 'd', $value);
        }

        if (is_numeric($res)) {
            return bcmul($res, '1', $decimals);
        }

        return '0';
    }
}
