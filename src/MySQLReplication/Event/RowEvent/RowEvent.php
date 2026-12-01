<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use DateTime;
use Exception;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinaryDataReader\DecimalDecoder;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\Config\Config;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Event\DTO\DeleteRowsDTO;
use MySQLReplication\Event\DTO\PartialUpdateRowsDTO;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\UpdateRowsDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\EventCommon;
use MySQLReplication\Event\EventInfo;
use MySQLReplication\Event\UndecodableEventException;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderService;
use MySQLReplication\Repository\RepositoryInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class RowEvent extends EventCommon
{
    private static array $bitCountInByte = [
        0,
        1,
        1,
        2,
        1,
        2,
        2,
        3,
        1,
        2,
        2,
        3,
        2,
        3,
        3,
        4,
        1,
        2,
        2,
        3,
        2,
        3,
        3,
        4,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        1,
        2,
        2,
        3,
        2,
        3,
        3,
        4,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        1,
        2,
        2,
        3,
        2,
        3,
        3,
        4,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        4,
        5,
        5,
        6,
        5,
        6,
        6,
        7,
        1,
        2,
        2,
        3,
        2,
        3,
        3,
        4,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        4,
        5,
        5,
        6,
        5,
        6,
        6,
        7,
        2,
        3,
        3,
        4,
        3,
        4,
        4,
        5,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        4,
        5,
        5,
        6,
        5,
        6,
        6,
        7,
        3,
        4,
        4,
        5,
        4,
        5,
        5,
        6,
        4,
        5,
        5,
        6,
        5,
        6,
        6,
        7,
        4,
        5,
        5,
        6,
        5,
        6,
        6,
        7,
        5,
        6,
        6,
        7,
        6,
        7,
        7,
        8,
    ];

    private ?TableMap $currentTableMap;

    private readonly TableMapBuilder $tableMapBuilder;

    public function __construct(
        RepositoryInterface $repository,
        protected BinaryDataReader $binaryDataReader,
        protected EventInfo $eventInfo,
        private readonly TableMapCache $tableMapCache,
        private readonly Config $config,
        protected BinLogServerInfo $binLogServerInfo,
        private readonly LoggerInterface $logger,
        private readonly FilteredTables $filteredTables = new FilteredTables()
    ) {
        parent::__construct($eventInfo, $binaryDataReader, $binLogServerInfo);

        $this->tableMapBuilder = new TableMapBuilder($repository, $config, $logger, $binLogServerInfo->writesYearSignedness());
    }

    /**
     * This describes the structure of a table.
     * It's send before a change append on a table.
     * An end user of the lib should have no usage of this
     */
    public function makeTableMapDTO(): ?TableMapDTO
    {
        $data = [];
        $data['table_id'] = $this->binaryDataReader->readTableId();
        $this->binaryDataReader->advance(2);
        $data['schema_length'] = $this->binaryDataReader->readUInt8();
        $data['schema_name'] = $this->binaryDataReader->read($data['schema_length']);

        if ($this->config->checkDataBasesOnly($data['schema_name']) || $this->config->checkDataBasesIgnore($data['schema_name'])) {
            $this->filteredTables->add($data['table_id']);

            return null;
        }

        $this->binaryDataReader->advance(1);
        $data['table_length'] = $this->binaryDataReader->readUInt8();
        $data['table_name'] = $this->binaryDataReader->read($data['table_length']);

        if ($this->config->checkTablesOnly($data['table_name']) || $this->config->checkTablesIgnore($data['table_name'])) {
            $this->filteredTables->add($data['table_id']);

            return null;
        }

        $this->binaryDataReader->advance(1);
        $data['columns_amount'] = (int)$this->binaryDataReader->readCodedBinary();
        $data['column_types'] = $this->binaryDataReader->read($data['columns_amount']);

        if ($this->tableMapCache->has($data['table_id'])) {
            return new TableMapDTO($this->eventInfo, $this->tableMapCache->get($data['table_id']));
        }

        $this->binaryDataReader->readCodedBinary();

        $tableMap = $this->tableMapBuilder->build(
            $this->binaryDataReader,
            $this->eventInfo,
            $data['schema_name'],
            $data['table_name'],
            $data['table_id'],
            $data['columns_amount'],
            $data['column_types']
        );

        $this->tableMapCache->set($data['table_id'], $tableMap);

        return new TableMapDTO($this->eventInfo, $tableMap);
    }

    public function makeWriteRowsDTO(): ?WriteRowsDTO
    {
        $this->currentTableMap = $this->findTableMap();
        if ($this->currentTableMap === null) {
            return null;
        }

        $values = $this->getValues();

        return new WriteRowsDTO($this->eventInfo, $this->currentTableMap, count($values), $values);
    }

    public function makeDeleteRowsDTO(): ?DeleteRowsDTO
    {
        $this->currentTableMap = $this->findTableMap();
        if ($this->currentTableMap === null) {
            return null;
        }

        $values = $this->getValues();

        return new DeleteRowsDTO($this->eventInfo, $this->currentTableMap, count($values), $values);
    }

    public function makeUpdateRowsDTO(): ?UpdateRowsDTO
    {
        $this->currentTableMap = $this->findTableMap();
        if ($this->currentTableMap === null) {
            return null;
        }

        $values = $this->getUpdateValues();

        return new UpdateRowsDTO($this->eventInfo, $this->currentTableMap, count($values), $values);
    }

    public function makePartialUpdateRowsDTO(): ?PartialUpdateRowsDTO
    {
        $this->currentTableMap = $this->findTableMap();
        if ($this->currentTableMap === null) {
            return null;
        }

        $jsonColumns = 0;
        foreach ($this->currentTableMap->columnDTOCollection as $columnDTO) {
            $jsonColumns += (int)($columnDTO->type === ConstFieldType::JSON);
        }

        $values = $this->getUpdateValues($jsonColumns);

        return new PartialUpdateRowsDTO($this->eventInfo, $this->currentTableMap, count($values), $values);
    }

    /**
     * @param int|null $jsonColumns for a partial update: how many JSON columns the table has
     */
    private function getUpdateValues(?int $jsonColumns = null): array
    {
        if ($this->currentTableMap === null) {
            throw new RuntimeException('Current table map is missing!');
        }

        $columnsBinarySize = $this->getColumnsBinarySize($this->currentTableMap->columnsAmount);
        $beforeBinaryData = $this->binaryDataReader->read($columnsBinarySize);
        $afterBinaryData = $this->binaryDataReader->read($columnsBinarySize);

        $values = [];
        while (!$this->binaryDataReader->isComplete($this->eventInfo->getSizeNoHeader())) {
            $before = $this->getColumnData($beforeBinaryData);
            // a partial update starts the after image with the value options; bit 1: a bitmap of the JSON
            // columns logged as edits follows
            $partialColumns = $jsonColumns !== null && ((int)$this->binaryDataReader->readCodedBinary() & 1) === 1
                ? $this->binaryDataReader->read($this->getColumnsBinarySize($jsonColumns))
                : null;
            $values[] = [
                'before' => $before,
                'after' => $this->getColumnData($afterBinaryData, $partialColumns),
            ];
        }

        return $values;
    }

    protected function findTableMap(): ?TableMap
    {
        $tableId = $this->binaryDataReader->readTableId();
        $this->binaryDataReader->advance(2);

        if (in_array(
            $this->eventInfo->type,
            [
                ConstEventType::DELETE_ROWS_EVENT_V2->value,
                ConstEventType::WRITE_ROWS_EVENT_V2->value,
                ConstEventType::UPDATE_ROWS_EVENT_V2->value,
                ConstEventType::PARTIAL_UPDATE_ROWS_EVENT->value,
            ],
            true
        )) {
            // v2 extra data: a 2-byte length that counts itself, then extra-row-info such as the
            // partition id MySQL 8.0.16+ writes for partitioned tables (and NDB info). Skip it whole.
            $extraDataLength = $this->binaryDataReader->readUInt16();
            if ($extraDataLength > 2) {
                $this->binaryDataReader->advance($extraDataLength - 2);
            }
        }

        $this->binaryDataReader->readCodedBinary();

        if ($this->tableMapCache->has($tableId)) {
            return $this->tableMapCache->get($tableId);
        }

        // 0xffffff is the dummy table id of an event that only closes a statement and carries no rows
        if (!$this->filteredTables->has($tableId) && $tableId !== '16777215') {
            UndecodableEventException::throwUnlessSkipped(
                $this->config,
                $this->logger,
                $this->eventInfo,
                'no table map for table id ' . $tableId
            );
        }

        return null;
    }

    /**
     * For an event that cannot be decoded: whether its table was filtered out, so nothing wanted is lost.
     * Reads the table id from the start of the event.
     */
    public function belongsToFilteredTable(): bool
    {
        return $this->filteredTables->has($this->binaryDataReader->readTableId());
    }

    protected function getValues(): array
    {
        // if we don't get columns from information schema we don't know how to assign them
        if ($this->currentTableMap === null || $this->currentTableMap->columnDTOCollection->isEmpty()) {
            return [];
        }

        $binaryData = $this->binaryDataReader->read($this->getColumnsBinarySize($this->currentTableMap->columnsAmount));

        $values = [];
        while (!$this->binaryDataReader->isComplete($this->eventInfo->getSizeNoHeader())) {
            $values[] = $this->getColumnData($binaryData);
        }

        return $values;
    }

    protected function getColumnsBinarySize(int $columnsAmount): int
    {
        return (int)(($columnsAmount + 7) / 8);
    }

    protected function getIgnore(ColumnDTO $columnDTO): null
    {
        $this->binaryDataReader->advance($columnDTO->lengthSize);

        return null;
    }

    protected function getYear(): ?int
    {
        $year = $this->binaryDataReader->readUInt8();

        return $year === 0 ? null : 1900 + $year;
    }

    /**
     * @param string|null $partialColumns for a partial update: one bit per JSON column of the table, set when the
     *                                    column holds edits instead of a document
     */
    protected function getColumnData(string $colsBitmap, ?string $partialColumns = null): array
    {
        if ($this->currentTableMap === null) {
            throw new RuntimeException('Current table map is missing!');
        }

        $values = [];

        // null bitmap length = (bits set in 'columns-present-bitmap'+7)/8
        // see http://dev.mysql.com/doc/internals/en/rows-event.html
        $nullBitmap = $this->binaryDataReader->read($this->getColumnsBinarySize($this->bitCount($colsBitmap)));
        $nullBitmapIndex = 0;
        $jsonColumnIndex = -1;

        foreach ($this->currentTableMap->columnDTOCollection as $i => $columnDTO) {
            $name = $columnDTO->getName();
            $type = $columnDTO->type;
            $isPartial = false;
            if ($type === ConstFieldType::JSON) {
                ++$jsonColumnIndex;
                $isPartial = $partialColumns !== null && $this->bitGet($partialColumns, $jsonColumnIndex) !== 0;
            }

            if ($this->bitGet($colsBitmap, $i) === 0) {
                $values[$name] = null;
                continue;
            }

            if ($this->isNull($nullBitmap, $nullBitmapIndex)) {
                $values[$name] = null;
            } else {
                $values[$name] = match ($type) {
                    ConstFieldType::IGNORE => $this->getIgnore($columnDTO),
                    ConstFieldType::TINY => $columnDTO->isUnsigned() ? $this->binaryDataReader->readUInt8() : $this->binaryDataReader->readInt8(),
                    ConstFieldType::SHORT => $columnDTO->isUnsigned() ? $this->binaryDataReader->readUInt16() : $this->binaryDataReader->readInt16(),
                    ConstFieldType::LONG => $columnDTO->isUnsigned() ? $this->binaryDataReader->readUInt32() : $this->binaryDataReader->readInt32(),
                    ConstFieldType::LONGLONG => $columnDTO->isUnsigned() ? $this->binaryDataReader->readUInt64() : $this->binaryDataReader->readInt64(),
                    ConstFieldType::INT24 => $columnDTO->isUnsigned() ? $this->binaryDataReader->readUInt24() : $this->binaryDataReader->readInt24(),
                    // http://dev.mysql.com/doc/refman/5.7/en/floating-point-types.html FLOAT(7,4)
                    ConstFieldType::FLOAT => round($this->binaryDataReader->readFloat(), 4),
                    ConstFieldType::DOUBLE => $this->binaryDataReader->readDouble(),
                    ConstFieldType::VARCHAR, ConstFieldType::STRING => $columnDTO->maxLength > 255 ? $this->getString(2) : $this->getString(
                        1
                    ),
                    ConstFieldType::NEWDECIMAL => $this->getDecimal($columnDTO),
                    ConstFieldType::BLOB, ConstFieldType::GEOMETRY => $this->getString($columnDTO->lengthSize),
                    ConstFieldType::DATETIME => $this->getDatetime(),
                    ConstFieldType::DATETIME2 => $this->getDatetime2($columnDTO),
                    ConstFieldType::TIMESTAMP => date('Y-m-d H:i:s', $this->binaryDataReader->readUInt32()),
                    ConstFieldType::TIME => $this->getTime(),
                    ConstFieldType::TIME2 => $this->getTime2($columnDTO),
                    ConstFieldType::TIMESTAMP2 => $this->getTimestamp2($columnDTO),
                    ConstFieldType::DATE => $this->getDate(),
                    // https://dev.mysql.com/doc/refman/5.7/en/year.html
                    ConstFieldType::YEAR => $this->getYear(),
                    ConstFieldType::ENUM => $this->getEnum($columnDTO),
                    ConstFieldType::SET => $this->getSet($columnDTO),
                    ConstFieldType::BIT => $this->getBit($columnDTO),
                    ConstFieldType::JSON => $isPartial
                        ? PartialJsonUpdate::fromBinary($this->getString($columnDTO->lengthSize))
                        : JsonBinaryDecoderService::makeJsonBinaryDecoder(
                            $this->getString($columnDTO->lengthSize)
                        )->parseToString(),
                    default => throw new MySQLReplicationException('Unknown row type: ' . $type),
                };
            }

            ++$nullBitmapIndex;
        }

        return $values;
    }

    protected function bitCount(string $bitmap): int
    {
        $n = 0;
        $bitmapLength = strlen($bitmap);
        for ($i = 0; $i < $bitmapLength; ++$i) {
            $n += self::$bitCountInByte[ord($bitmap[$i])];
        }

        return $n;
    }

    protected function bitGet(string $bitmap, int $position): int
    {
        return $this->getBitFromBitmap($bitmap, $position) & (1 << ($position & 7));
    }

    protected function getBitFromBitmap(string $bitmap, int $position): int
    {
        return ord($bitmap[(int)($position / 8)]);
    }

    protected function isNull(string $nullBitmap, int $position): bool
    {
        return ($this->getBitFromBitmap($nullBitmap, $position) & (1 << ($position % 8))) > 0;
    }

    protected function getString(int $size): string
    {
        return $this->binaryDataReader->readLengthString($size);
    }

    protected function getDecimal(ColumnDTO $columnDTO): string
    {
        return DecimalDecoder::decode($this->binaryDataReader, $columnDTO->precision, $columnDTO->decimals);
    }

    protected function getDatetime(): ?string
    {
        $value = $this->binaryDataReader->readUInt64();
        // nasty mysql 0000-00-00 dates
        if ($value === '0') {
            return null;
        }

        return $this->dateFormatter($value);
    }

    /**
     * Date Time
     * 1 bit  sign           (1= non-negative, 0= negative)
     * 17 bits year*13+month  (year 0-9999, month 0-12)
     * 5 bits day            (0-31)
     * 5 bits hour           (0-23)
     * 6 bits minute         (0-59)
     * 6 bits second         (0-59)
     * ---------------------------
     * 40 bits = 5 bytes
     *
     * @link https://dev.mysql.com/doc/internals/en/date-and-time-data-type-representation.html
     */
    protected function getDatetime2(ColumnDTO $columnDTO): ?string
    {
        $data = $this->binaryDataReader->readIntBeBySize(5);

        $yearMonth = $this->binaryDataReader->getBinarySlice($data, 1, 17, 40);

        $year = (int)($yearMonth / 13);
        $month = $yearMonth % 13;
        $day = $this->binaryDataReader->getBinarySlice($data, 18, 5, 40);
        $hour = $this->binaryDataReader->getBinarySlice($data, 23, 5, 40);
        $minute = $this->binaryDataReader->getBinarySlice($data, 28, 6, 40);
        $second = $this->binaryDataReader->getBinarySlice($data, 34, 6, 40);
        $fsp = $this->getFSP($columnDTO);

        $formattedDate = $this->dateFormatter($year . '-' . $month . '-' . $day . ' ' . $hour . ':' . $minute . ':' . $second);
        if ($formattedDate !== null) {
            if ($fsp > 0) {
                return vsprintf('%s.%06u', [$formattedDate, $fsp]);
            }
            return $formattedDate;
        }

        return null;
    }

    protected function dateFormatter(string $date): ?string
    {
        try {
            $dateTime = new DateTime($date);
        } catch (Exception $exception) {
            $dateTime = DateTime::createFromFormat('YmdHis', $date);
            if ($dateTime === false) {
                $this->logger->warning('Failed to parse date "' . $date);
                return null;
            }
        }

        $formattedDate = $dateTime->format('Y-m-d H:i:s');
        if (DateTime::getLastErrors() !== false) {
            $this->logger->warning('Failed to parse date "' . $date);
            return null;
        }

        return $formattedDate;
    }

    /**
     * @link https://dev.mysql.com/doc/internals/en/date-and-time-data-type-representation.html
     */
    protected function getFSP(ColumnDTO $columnDTO): string
    {
        $read = 0;
        $time = '';
        $fsp = $columnDTO->fsp;
        if ($fsp === 1 || $fsp === 2) {
            $read = 1;
        } elseif ($fsp === 3 || $fsp === 4) {
            $read = 2;
        } elseif ($fsp === 5 || $fsp === 6) {
            $read = 3;
        }
        if ($read > 0) {
            $microsecond = $this->binaryDataReader->readIntBeBySize($read);
            if ($fsp % 2 !== 0) {
                $microsecond = (int)($microsecond / 10);
            }
            $time = $microsecond * (10 ** (6 - $fsp));
        }

        return (string)$time;
    }

    protected function getTime(): string
    {
        $data = $this->binaryDataReader->readUInt24();
        if ($data === 0) {
            return '00:00:00';
        }

        return sprintf('%s%02d:%02d:%02d', $data < 0 ? '-' : '', $data / 10000, ($data % 10000) / 100, $data % 100);
    }

    /**
     * TIME2 (MySQL 5.6.4+), my_time_packed_from_binary() in mysys/my_time.cc: a big-endian
     * integer part offset by 0x800000 (1 bit sign, 1 unused, 10 bits hour, 6 bits minute,
     * 6 bits second), then 0-3 bytes of fraction whose sign follows the integer part.
     * Hours run to 838 and values can be negative, so this must not go through DateTime.
     */
    protected function getTime2(ColumnDTO $columnDTO): string
    {
        $intPart = $this->binaryDataReader->readUInt24Be() - 0x800000;
        $fsp = $columnDTO->fsp;

        // fraction bytes and the factor that turns them into microseconds
        [$fracBytes, $scale] = match ($fsp) {
            1, 2 => [1, 10000],
            3, 4 => [2, 100],
            5, 6 => [3, 1],
            default => [0, 0],
        };

        $frac = match ($fracBytes) {
            1 => $this->binaryDataReader->readUInt8(),
            2 => $this->binaryDataReader->readUInt16Be(),
            3 => $this->binaryDataReader->readUInt24Be(),
            default => 0,
        };
        // a negative value stores its fraction as a borrow from the integer part
        if ($intPart < 0 && $frac !== 0) {
            ++$intPart;
            $frac -= 1 << (8 * $fracBytes);
        }
        $microseconds = $frac * $scale;

        // keep the parts apart rather than packing them into one 48-bit value, so this also fits 32-bit PHP
        $sign = $intPart < 0 || $microseconds < 0 ? '-' : '';
        $hms = abs($intPart);
        $time = sprintf('%s%02d:%02d:%02d', $sign, ($hms >> 12) & 0x3FF, ($hms >> 6) & 0x3F, $hms & 0x3F);

        return $fsp > 0 ? $time . '.' . sprintf('%06d', abs($microseconds)) : $time;
    }

    protected function getTimestamp2(ColumnDTO $columnDTO): string
    {
        $datetime = date('Y-m-d H:i:s', $this->binaryDataReader->readInt32Be());
        $fsp = $this->getFSP($columnDTO);
        if ($fsp !== '') {
            // getFSP() returns microseconds without leading zeros (.012 -> "12000")
            $datetime .= '.' . str_pad($fsp, 6, '0', STR_PAD_LEFT);
        }

        return $datetime;
    }

    protected function getDate(): ?string
    {
        $time = $this->binaryDataReader->readUInt24();
        if ($time === 0) {
            return null;
        }

        $year = ($time & ((1 << 15) - 1) << 9) >> 9;
        $month = ($time & ((1 << 4) - 1) << 5) >> 5;
        $day = ($time & ((1 << 5) - 1));
        if ($year === 0 || $month === 0 || $day === 0) {
            return null;
        }

        return (new DateTime())->setDate($year, $month, $day)
            ->format('Y-m-d');
    }

    protected function getEnum(ColumnDTO $columnDTO): string
    {
        // ENUM storage is always 1 or 2 bytes (max 65535 members), never the 8-byte case
        $value = (int)$this->binaryDataReader->readUIntBySize($columnDTO->size) - 1;

        // check if given value exists in enums, if there not existing enum mysql returns empty string.
        if (array_key_exists($value, $columnDTO->getEnumValues())) {
            return $columnDTO->getEnumValues()[$value];
        }

        return '';
    }

    protected function getSet(ColumnDTO $columnDTO): array
    {
        // we read set columns as a bitmap telling us which options are enabled
        // note: a SET with all 64 members enabled overflows a native PHP int (see
        // BinaryDataReader::readUIntBySize()); this cast keeps existing behavior for that
        // already-unsupported edge case rather than changing it here
        $bitMask = (int)$this->binaryDataReader->readUIntBySize($columnDTO->size);
        $sets = [];
        foreach ($columnDTO->getSetValues() as $k => $item) {
            if (($bitMask & (2 ** $k)) !== 0) {
                $sets[] = $item;
            }
        }

        return $sets;
    }

    protected function getBit(ColumnDTO $columnDTO): string
    {
        $res = '';
        for ($byte = 0; $byte < $columnDTO->bytes; ++$byte) {
            $data = $this->binaryDataReader->readUInt8();
            if ($byte === 0) {
                if ($columnDTO->bytes === 1) {
                    $end = $columnDTO->bits;
                } else {
                    $end = $columnDTO->bits % 8;
                    if ($end === 0) {
                        $end = 8;
                    }
                }
            } else {
                $end = 8;
            }

            $res .= sprintf('%0' . $end . 'b', $data & ((1 << $end) - 1));
        }

        return $res;
    }
}
