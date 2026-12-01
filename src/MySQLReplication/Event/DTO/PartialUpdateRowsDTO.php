<?php

declare(strict_types=1);

namespace MySQLReplication\Event\DTO;

/**
 * An update logged with binlog_row_value_options=PARTIAL_JSON. It is delivered as an update; in the "after" image
 * a JSON column that was changed in place holds a PartialJsonUpdate (the edits) instead of the document.
 */
class PartialUpdateRowsDTO extends UpdateRowsDTO
{
}
