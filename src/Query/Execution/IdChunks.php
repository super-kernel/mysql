<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Execution;

use Generator;
use InvalidArgumentException;
use LogicException;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Query\Clause\Column;
use SuperKernel\Mysql\Query\Clause\Condition;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Compiler\SelectCompiler;

use function array_key_exists;
use function array_key_last;
use function count;
use function sprintf;
use function strrpos;
use function substr;

/**
 * Reads a query's rows in chunks ordered by a key column, each chunk one statement after the last key of the one
 * before, so that no result stays open on the connection.
 *
 * @internal
 */
final class IdChunks
{
    /**
     * @param string      $column The key column, unique and increasing, such as id or orders.id
     * @param string|null $key    The key's name in a row; null takes the column's name after its table
     *
     * @return Generator<int, non-empty-list<array<string, mixed>>>
     *
     * @throws InvalidArgumentException When the size is below 1, or the column is not accepted
     * @throws LogicException           When the query is ordered or limited, or a row lacks the key
     * @throws MysqlQueryException      When a statement fails
     */
    public static function of(Database $database, QueryParts $parts, int $size, string $column, ?string $key): Generator
    {
        if (1 > $size) {
            throw new InvalidArgumentException('A MySQL chunk size must be at least 1.');
        }

        if ([] !== $parts->orders || null !== $parts->limit || null !== $parts->offset) {
            throw new LogicException(
                'chunkById() and lazyById() order and limit the query themselves; leave out orderBy(), limit(), and'
                . ' offset().',
            );
        }

        $position = strrpos($column, '.');
        $key ??= false === $position ? $column : substr($column, $position + 1);
        // The conditions so far stay together, so that the key condition after them restricts them all.
        $base = ([] === $parts->wheres ? $parts : $parts->withGroupedWheres())
            ->withOrder(Fragments::join(' ', Column::of($column), 'ASC'))
            ->withLimit($size);
        $last = null;

        do {
            $query = null === $last ? $base : $base->withWhere('AND', Condition::compare($column, '>', $last, true));
            $statement = SelectCompiler::of($query);
            $rows = $database->select($statement->sql, $statement->bindings, $parts->timeout);

            if ([] === $rows) {
                return;
            }

            $lastRow = $rows[array_key_last($rows)];

            if (!array_key_exists($key, $lastRow)) {
                throw new LogicException(sprintf('chunkById() and lazyById() need the key "%s" in every row.', $key));
            }

            $last = $lastRow[$key];

            yield $rows;
        } while (count($rows) === $size);
    }
}
