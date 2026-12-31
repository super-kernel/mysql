<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Compiler;

use InvalidArgumentException;
use LogicException;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\Identifier;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Clause\RowValues;
use SuperKernel\Mysql\Query\Clause\Target;
use SuperKernel\Mysql\Query\Clause\Value;
use SuperKernel\Mysql\Query\Expression;

use function array_values;
use function is_int;
use function is_string;
use function substr;

/**
 * Writes an INSERT of rows, of a query's rows, or of rows that update the ones whose unique key they repeat.
 *
 * @internal
 */
final class InsertCompiler
{
    /** The alias of the inserted row in ON DUPLICATE KEY UPDATE, which MySQL 8.0.19 introduced */
    private const string ROW = '`superkernel_row`';

    /**
     * The prefix of the inserted row's column aliases, which differ from the table's columns, so that an unqualified
     * name in the update is the row's current value and `new_<column>` the inserted one.
     */
    private const string PREFIX = 'new_';

    /**
     * @param array<array-key, mixed> $rows One row keyed by column, or a list of such rows
     *
     * @throws InvalidArgumentException When the rows are not accepted
     * @throws LogicException           When the query has no table
     */
    public static function insert(QueryParts $parts, array $rows, bool $ignore): Expression
    {
        [$columns, $values] = RowValues::of($rows);

        return Fragments::join(
            ' ',
            $ignore ? 'INSERT IGNORE INTO' : 'INSERT INTO',
            Target::table($parts),
            RowValues::columnList($columns),
            'VALUES',
            $values,
        );
    }

    /**
     * @param list<string> $columns The columns that the query's rows fill, in order
     *
     * @throws InvalidArgumentException When there is no column, or a column is no plain name
     * @throws LogicException           When the query has no table
     */
    public static function using(QueryParts $parts, array $columns, Expression $query): Expression
    {
        if ([] === $columns) {
            throw new InvalidArgumentException('A MySQL insert from a query needs the columns that it fills.');
        }

        $quoted = [];

        foreach ($columns as $column) {
            $quoted[] = Identifier::name($column);
        }

        return Fragments::join(' ', 'INSERT INTO', Target::table($parts), RowValues::columnList($quoted), $query);
    }

    /**
     * @param array<array-key, mixed>      $rows   One row keyed by column, or a list of such rows
     * @param array<array-key, mixed>|null $update The columns to update on a duplicate key: a column name takes the
     *                                             inserted row's value, and a value keyed by its column sets that
     *                                             value; null updates every inserted column
     *
     * @throws InvalidArgumentException When the rows or the update are not accepted
     * @throws LogicException           When the query has no table
     */
    public static function upsert(QueryParts $parts, array $rows, ?array $update): Expression
    {
        [$columns, $values] = RowValues::of($rows);
        $aliases = [];
        $assignments = [];

        foreach ($columns as $column) {
            // RowValues quotes plain names, which hold no backtick, so the name lies between the first and last one.
            $aliases[$column] = Identifier::name(self::PREFIX . substr($column, 1, -1));
        }

        if (null === $update) {
            foreach ($aliases as $column => $alias) {
                $assignments[] = $column . ' = ' . self::ROW . '.' . $alias;
            }
        } elseif ([] === $update) {
            throw new InvalidArgumentException('A MySQL upsert needs at least one column to update, or null for all.');
        }

        foreach ($update ?? [] as $key => $value) {
            if (!is_int($key)) {
                $assignments[] = Fragments::join(' = ', Identifier::name($key), Value::of($value));

                continue;
            }

            if (!is_string($value)) {
                throw new InvalidArgumentException('A MySQL upsert lists the columns to update by name.');
            }

            $assignments[] = Identifier::name($value) . ' = ' . self::ROW . '.'
                . Identifier::name(self::PREFIX . $value);
        }

        return Fragments::join(
            ' ',
            'INSERT INTO',
            Target::table($parts),
            RowValues::columnList($columns),
            'VALUES',
            $values,
            'AS ' . self::ROW,
            RowValues::columnList(array_values($aliases)),
            'ON DUPLICATE KEY UPDATE',
            Fragments::join(', ', ...$assignments),
        );
    }
}
