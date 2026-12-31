<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use SuperKernel\Mysql\Query\Expression;
use SuperKernel\Mysql\Query\QueryBuilder;

/**
 * Turns a value that a builder method takes into SQL: a placeholder with its binding, an Expression as it is, or a
 * query as a parenthesized subquery.
 *
 * @internal
 */
final class Value
{
    public static function of(mixed $value): Expression
    {
        return match (true) {
            $value instanceof Expression   => $value,
            $value instanceof QueryBuilder => new Expression('(' . $value->toSql() . ')', $value->bindings()),
            default                        => new Expression('?', [
                $value,
            ]),
        };
    }
}
