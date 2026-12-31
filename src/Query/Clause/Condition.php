<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;
use SuperKernel\Mysql\Query\Expression;
use SuperKernel\Mysql\Query\QueryBuilder;

use function array_fill;
use function array_is_list;
use function count;
use function implode;
use function is_array;

/**
 * Writes the conditions of WHERE, HAVING, and join clauses.
 *
 * @internal
 */
final class Condition
{
    /**
     * @param bool $operatorGiven Whether the caller passed an operator, so that $value holds the value; otherwise
     *                            $operator holds the value, compared with =
     *
     * @throws InvalidArgumentException When the column, the operator, or the value is not accepted: null, which no
     *                                  comparison matches, and arrays, which belong in an IN condition
     */
    public static function compare(
        string|Expression $column,
        mixed             $operator,
        mixed             $value,
        bool              $operatorGiven,
    ): Expression
    {
        if (!$operatorGiven) {
            $value = $operator;
            $operator = '=';
        }

        if (null === $value) {
            throw new InvalidArgumentException(
                'A MySQL comparison with null matches no row; use whereNull() or whereNotNull() instead.',
            );
        }

        if (is_array($value)) {
            throw new InvalidArgumentException('A MySQL comparison takes one value; use whereIn() for a list.');
        }

        return Fragments::join(' ', Column::of($column), Operator::of($operator), Value::of($value));
    }

    /** @throws InvalidArgumentException When the column is no column name that the builder accepts */
    public static function null(string|Expression $column, bool $not): Expression
    {
        return Fragments::join(' ', Column::of($column), $not ? 'IS NOT NULL' : 'IS NULL');
    }

    /**
     * @param array<array-key, mixed>|QueryBuilder $values A list of values, or a subquery
     *
     * @throws InvalidArgumentException When the values are no list or hold null, which IN never matches
     */
    public static function in(string|Expression $column, array|QueryBuilder $values, bool $not): Expression
    {
        if ($values instanceof QueryBuilder) {
            return Fragments::join(' ', Column::of($column), $not ? 'NOT IN' : 'IN', Value::of($values));
        }

        if (!array_is_list($values)) {
            throw new InvalidArgumentException('The values of a MySQL IN condition must be a list.');
        }

        // An empty list matches no row, and an empty NOT IN every row; MySQL refuses the empty parentheses.
        if ([] === $values) {
            return new Expression($not ? 'TRUE' : 'FALSE');
        }

        foreach ($values as $value) {
            if (null === $value) {
                throw new InvalidArgumentException(
                    'A MySQL IN condition never matches null; add whereNull() or orWhereNull() for it.',
                );
            }
        }

        return Fragments::join(
            ' ',
            Column::of($column),
            $not ? 'NOT IN' : 'IN',
            new Expression('(' . implode(', ', array_fill(0, count($values), '?')) . ')', $values),
        );
    }

    /** @throws InvalidArgumentException When the column is no column name that the builder accepts */
    public static function between(string|Expression $column, mixed $minimum, mixed $maximum, bool $not): Expression
    {
        if (null === $minimum || null === $maximum) {
            throw new InvalidArgumentException('The bounds of a MySQL BETWEEN condition must not be null.');
        }

        return Fragments::join(
            ' ',
            Column::of($column),
            $not ? 'NOT BETWEEN' : 'BETWEEN',
            Value::of($minimum),
            'AND',
            Value::of($maximum),
        );
    }

    /** @throws InvalidArgumentException When a column or the operator is not accepted */
    public static function columns(string|Expression $first, string $operator, string|Expression $second): Expression
    {
        return Fragments::join(' ', Column::of($first), Operator::of($operator), Column::of($second));
    }

    public static function exists(QueryBuilder $query, bool $not): Expression
    {
        return Fragments::join(' ', $not ? 'NOT EXISTS' : 'EXISTS', Value::of($query));
    }

    /**
     * @param list<array{string, Expression}> $conditions Each condition after AND or OR
     *
     * @throws InvalidArgumentException When the group holds no condition
     */
    public static function group(array $conditions): Expression
    {
        if ([] === $conditions) {
            throw new InvalidArgumentException('A group of MySQL conditions must add at least one condition.');
        }

        return Fragments::join('', '(', ConditionList::of($conditions), ')');
    }
}
