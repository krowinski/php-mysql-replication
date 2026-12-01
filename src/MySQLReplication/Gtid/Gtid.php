<?php

declare(strict_types=1);

namespace MySQLReplication\Gtid;

use MySQLReplication\BinaryDataReader\BinaryDataReader;

class Gtid
{
    private array $intervals = [];
    private ?string $string = null;
    private string $sid;

    public function __construct(string $gtid)
    {
        if ((bool)preg_match('/^([0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12})((?::[0-9-]+)+)$/', trim($gtid), $matches) === false) {
            throw new GtidException(GtidException::INCORRECT_GTID_MESSAGE, GtidException::INCORRECT_GTID_CODE);
        }

        $this->sid = strtolower($matches[1]);
        foreach (array_filter(explode(':', $matches[2]), static fn (string $part): bool => $part !== '') as $k) {
            $bounds = explode('-', $k);
            // [first, last] transaction numbers, both included
            $this->intervals[] = [(int)$bounds[0], (int)($bounds[1] ?? $bounds[0])];
        }
        $this->sid = str_replace('-', '', $this->sid);
    }

    public function getEncoded(): string
    {
        $buffer = pack('H*', $this->sid);
        $buffer .= BinaryDataReader::pack64bit(count($this->intervals));

        foreach ($this->intervals as [$first, $last]) {
            $buffer .= BinaryDataReader::pack64bit($first);
            // MySQL GTID intervals are [start, stop) - stop is one past the last
            // included transaction number, not the inclusive endpoint.
            $buffer .= BinaryDataReader::pack64bit($last + 1);
        }

        return $buffer;
    }

    public function hasSameSid(self $gtid): bool
    {
        return $this->sid === $gtid->sid;
    }

    /**
     * Adds the transactions of another GTID of the same SID, joining overlapping and adjacent intervals.
     */
    public function merge(self $gtid): void
    {
        $intervals = [...$this->intervals, ...$gtid->intervals];
        sort($intervals);

        $merged = [array_shift($intervals)];
        foreach ($intervals as [$first, $last]) {
            $index = array_key_last($merged);
            if ($first <= $merged[$index][1] + 1) {
                $merged[$index][1] = max($merged[$index][1], $last);
            } else {
                $merged[] = [$first, $last];
            }
        }

        $this->intervals = $merged;
        $this->string = null;
    }

    public function __toString(): string
    {
        if ($this->string === null) {
            $string = self::formatSid($this->sid);
            foreach ($this->intervals as [$first, $last]) {
                $string .= ':' . ($first === $last ? $first : $first . '-' . $last);
            }
            $this->string = $string;
        }

        return $this->string;
    }

    /**
     * @param string $sid 32 hexadecimal digits
     */
    public static function formatSid(string $sid): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($sid, 4));
    }

    public function getEncodedLength(): int
    {
        // 16 bytes of SID and an 8 byte interval count, then 8 + 8 bytes per interval
        return 24 + 16 * count($this->intervals);
    }
}
