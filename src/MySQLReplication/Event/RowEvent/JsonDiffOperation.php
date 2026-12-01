<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

enum JsonDiffOperation: int
{
    case REPLACE = 0;
    case INSERT = 1;
    case REMOVE = 2;
}
