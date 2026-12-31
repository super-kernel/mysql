<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Compiler;

use InvalidArgumentException;
use LogicException;
use SuperKernel\Mysql\Query\Clause\Column;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Expression;

use function sprintf;
use function strtolower;

/**
 * Writes the queries that count, aggregate, or test the rows of a query.
 *
 * @internal
 */
final class AggregateCompiler
{
    /**
     * Count the rows that the query returns: directly for a plain query, and over the query as a derived table when
     * DISTINCT, GROUP BY, HAVING, UNION, LIMIT, or OFFSET shape its rows.
     *
     * @throws LogicException When the query cannot be written
     */
    public static function count(QueryParts $parts): Expression
    {
        if (
            !$parts->distinct
            && [] === $parts->groups
            && [] === $parts->havings
            && [] === $parts->unions
            && null === $parts->limit
            && null === $parts->offset
        ) {
            return SelectCompiler::of($parts->withColumns([
                new Expression('COUNT(*)'),
            ])->withoutOrders());
        }

        // Without a limit, the order of the rows changes nothing that is counted.
        return Fragments::join(
            ' ',
            'SELECT COUNT(*) FROM',
            Fragments::join(
                '',
                '(',
                SelectCompiler::of(null === $parts->limit ? $parts->withoutOrders() : $parts),
                ')',
            ),
            'AS `superkernel_count`',
        );
    }

    /**
     * @param string $function MAX, MIN, SUM, or AVG
     *
     * @throws InvalidArgumentException When the column is not accepted
     * @throws LogicException           When DISTINCT, GROUP BY, HAVING, UNION, LIMIT, or OFFSET shape the rows
     */
    public static function aggregate(QueryParts $parts, string $function, string|Expression $column): Expression
    {
        if (
            $parts->distinct
            || [] !== $parts->groups
            || [] !== $parts->havings
            || [] !== $parts->unions
            || null !== $parts->limit
            || null !== $parts->offset
        ) {
            throw new LogicException(sprintf(
                '%s() needs a query without distinct(), groupBy(), having(), union(), limit(), and offset(); aggregate'
                . ' a fromSub() query instead.',
                strtolower($function),
            ));
        }

        return SelectCompiler::of($parts->withColumns([
            Fragments::join('', $function . '(', Column::of($column), ')'),
        ])->withoutOrders());
    }

    /** @throws LogicException When the query cannot be written */
    public static function exists(QueryParts $parts): Expression
    {
        return Fragments::join('', 'SELECT EXISTS(', SelectCompiler::of($parts), ')');
    }
}
