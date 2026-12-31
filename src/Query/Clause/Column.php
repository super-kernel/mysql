<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;
use SuperKernel\Mysql\Query\Expression;

/**
 * Turns a column that a builder method takes, a name or an Expression, into SQL.
 *
 * @internal
 */
final class Column
{
    /** @throws InvalidArgumentException When a name is no column name that the builder accepts */
    public static function of(string|Expression $column): Expression
    {
        return $column instanceof Expression ? $column : new Expression(Identifier::quote($column));
    }
}
