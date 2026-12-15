<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Constants;

/** The kinds of property value that an entity column holds, each with its conversion to and from MySQL. */
enum ColumnType
{
    case Integer;
    case Float;
    case String;
    case Boolean;
    case DateTime;
    case Enum;
    case Json;
}
