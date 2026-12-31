<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query;

use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Query\Clause\Assignment;
use SuperKernel\Mysql\Query\Clause\Column;
use SuperKernel\Mysql\Query\Clause\Condition;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\Identifier;
use SuperKernel\Mysql\Query\Clause\Join;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Clause\Value;
use SuperKernel\Mysql\Query\Compiler\AggregateCompiler;
use SuperKernel\Mysql\Query\Compiler\InsertCompiler;
use SuperKernel\Mysql\Query\Compiler\SelectCompiler;
use SuperKernel\Mysql\Query\Compiler\WriteCompiler;
use SuperKernel\Mysql\Query\Execution\IdChunks;

use function array_is_list;
use function array_map;
use function array_values;
use function func_num_args;
use function strtoupper;

/**
 * A query on the coroutine's Database that it was created from, built by its methods and run by the terminal ones.
 *
 * Every building method returns a new query and leaves this one unchanged, so a query can be the base of several
 * others; keep the result: $query = $query->where(...). Every value is bound, and names are quoted: a column is a name,
 * table.column, table.*, or *, each but the stars optionally with AS alias, and any other SQL text is an Expression.
 * A comparison with null, which matches no row, is refused for whereNull(), and an update or a delete without a
 * condition is refused unless all() says that it is meant for every row.
 */
final readonly class QueryBuilder
{
    /** @internal Database::table() and Database::query() create the queries of the coroutine's database. */
    public function __construct(private Database   $database, private QueryParts $parts = new QueryParts())
    {
    }

    /**
     * Select these columns instead of the ones selected so far; no column selects every column.
     *
     * @throws InvalidArgumentException When a column is not accepted
     */
    public function select(string|Expression ...$columns): self
    {
        return new self($this->database, $this->parts->withColumns(array_values(array_map(Column::of(...), $columns))));
    }

    /** @throws InvalidArgumentException When a column is not accepted */
    public function addSelect(string|Expression ...$columns): self
    {
        return new self(
            $this->database,
            $this->parts->withAddedColumns(array_values(array_map(Column::of(...), $columns))),
        );
    }

    /**
     * Select an expression, such as selectRaw('COUNT(*) AS total').
     *
     * @param array<array-key, mixed> $bindings The values of the expression's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function selectRaw(string $sql, array $bindings = []): self
    {
        return new self($this->database, $this->parts->withAddedColumns([
            new Expression($sql, $bindings),
        ]));
    }

    public function distinct(bool $distinct = true): self
    {
        return new self($this->database, $this->parts->withDistinct($distinct));
    }

    /**
     * Read from this table instead: a table or schema.table, optionally with AS alias, or with the alias given.
     *
     * @throws InvalidArgumentException When the table or the alias is not accepted
     */
    public function from(string $table, ?string $alias = null): self
    {
        [$from, $quoted, $target] = Identifier::table($table, $alias);

        return new self($this->database, $this->parts->withFrom(new Expression($from), $quoted, $target));
    }

    /**
     * Read from the rows of another query, as a derived table with the alias.
     *
     * @throws InvalidArgumentException When the alias is no plain name
     */
    public function fromSub(self $query, string $alias): self
    {
        return new self(
            $this->database,
            $this->parts->withFrom(Fragments::join(' ', Value::of($query), 'AS', Identifier::name($alias)), null, null),
        );
    }

    /**
     * Add a condition after AND: where('state', 'open') compares with =, where('total', '>', 10) with the operator, and
     * where(fn (QueryBuilder $query) => $query->where(...)->orWhere(...)) adds the conditions that the callback builds
     * as one parenthesized group. The value may also be an Expression or a query, compared as a subquery.
     *
     * @param Closure(self): self|string|Expression $column
     *
     * @throws InvalidArgumentException When the column, the operator, or the value is not accepted, or a callback adds
     *                                  no condition
     */
    public function where(Closure|string|Expression $column, mixed $operator = null, mixed $value = null): self
    {
        if ($column instanceof Closure) {
            $group = $column(new self($this->database));

            if (!$group instanceof self) {
                throw new InvalidArgumentException('A condition callback must return the query that it built.');
            }

            return new self($this->database, $this->parts->withWhere('AND', Condition::group($group->parts->wheres)));
        }

        return new self(
            $this->database,
            $this->parts->withWhere('AND', Condition::compare($column, $operator, $value, 3 === func_num_args())),
        );
    }

    /**
     * Add a condition after OR, in the forms of where().
     *
     * @param Closure(self): self|string|Expression $column
     *
     * @throws InvalidArgumentException When the column, the operator, or the value is not accepted, or a callback adds
     *                                  no condition
     */
    public function orWhere(Closure|string|Expression $column, mixed $operator = null, mixed $value = null): self
    {
        if ($column instanceof Closure) {
            $group = $column(new self($this->database));

            if (!$group instanceof self) {
                throw new InvalidArgumentException('A condition callback must return the query that it built.');
            }

            return new self($this->database, $this->parts->withWhere('OR', Condition::group($group->parts->wheres)));
        }

        return new self(
            $this->database,
            $this->parts->withWhere('OR', Condition::compare($column, $operator, $value, 3 === func_num_args())),
        );
    }

    /** @throws InvalidArgumentException When the column is not accepted */
    public function whereNull(string|Expression $column): self
    {
        return new self($this->database, $this->parts->withWhere('AND', Condition::null($column, false)));
    }

    /** @throws InvalidArgumentException When the column is not accepted */
    public function whereNotNull(string|Expression $column): self
    {
        return new self($this->database, $this->parts->withWhere('AND', Condition::null($column, true)));
    }

    /** @throws InvalidArgumentException When the column is not accepted */
    public function orWhereNull(string|Expression $column): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::null($column, false)));
    }

    /** @throws InvalidArgumentException When the column is not accepted */
    public function orWhereNotNull(string|Expression $column): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::null($column, true)));
    }

    /**
     * Match a list of values, or the rows of a subquery; an empty list matches no row.
     *
     * @param array<array-key, mixed>|self $values
     *
     * @throws InvalidArgumentException When the column is not accepted, or the values are no list or hold null
     */
    public function whereIn(string|Expression $column, array|self $values): self
    {
        return new self($this->database, $this->parts->withWhere('AND', Condition::in($column, $values, false)));
    }

    /**
     * Match no value of the list, or no row of the subquery; an empty list matches every row.
     *
     * @param array<array-key, mixed>|self $values
     *
     * @throws InvalidArgumentException When the column is not accepted, or the values are no list or hold null
     */
    public function whereNotIn(string|Expression $column, array|self $values): self
    {
        return new self($this->database, $this->parts->withWhere('AND', Condition::in($column, $values, true)));
    }

    /**
     * @param array<array-key, mixed>|self $values
     *
     * @throws InvalidArgumentException When the column is not accepted, or the values are no list or hold null
     */
    public function orWhereIn(string|Expression $column, array|self $values): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::in($column, $values, false)));
    }

    /**
     * @param array<array-key, mixed>|self $values
     *
     * @throws InvalidArgumentException When the column is not accepted, or the values are no list or hold null
     */
    public function orWhereNotIn(string|Expression $column, array|self $values): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::in($column, $values, true)));
    }

    /** @throws InvalidArgumentException When the column is not accepted, or a bound is null */
    public function whereBetween(string|Expression $column, mixed $minimum, mixed $maximum): self
    {
        return new self(
            $this->database,
            $this->parts->withWhere('AND', Condition::between($column, $minimum, $maximum, false)),
        );
    }

    /** @throws InvalidArgumentException When the column is not accepted, or a bound is null */
    public function whereNotBetween(string|Expression $column, mixed $minimum, mixed $maximum): self
    {
        return new self(
            $this->database,
            $this->parts->withWhere('AND', Condition::between($column, $minimum, $maximum, true)),
        );
    }

    /** @throws InvalidArgumentException When the column is not accepted, or a bound is null */
    public function orWhereBetween(string|Expression $column, mixed $minimum, mixed $maximum): self
    {
        return new self(
            $this->database,
            $this->parts->withWhere('OR', Condition::between($column, $minimum, $maximum, false)),
        );
    }

    /** @throws InvalidArgumentException When the column is not accepted, or a bound is null */
    public function orWhereNotBetween(string|Expression $column, mixed $minimum, mixed $maximum): self
    {
        return new self(
            $this->database,
            $this->parts->withWhere('OR', Condition::between($column, $minimum, $maximum, true)),
        );
    }

    /**
     * Compare two columns, such as whereColumn('updated_at', '>', 'created_at').
     *
     * @throws InvalidArgumentException When a column or the operator is not accepted
     */
    public function whereColumn(string|Expression $first, string $operator, string|Expression $second): self
    {
        return new self(
            $this->database,
            $this->parts->withWhere('AND', Condition::columns($first, $operator, $second)),
        );
    }

    /** @throws InvalidArgumentException When a column or the operator is not accepted */
    public function orWhereColumn(string|Expression $first, string $operator, string|Expression $second): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::columns($first, $operator, $second)));
    }

    public function whereExists(self $query): self
    {
        return new self($this->database, $this->parts->withWhere('AND', Condition::exists($query, false)));
    }

    public function whereNotExists(self $query): self
    {
        return new self($this->database, $this->parts->withWhere('AND', Condition::exists($query, true)));
    }

    public function orWhereExists(self $query): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::exists($query, false)));
    }

    public function orWhereNotExists(self $query): self
    {
        return new self($this->database, $this->parts->withWhere('OR', Condition::exists($query, true)));
    }

    /**
     * @param array<array-key, mixed> $bindings The values of the condition's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        return new self($this->database, $this->parts->withWhere('AND', new Expression($sql, $bindings)));
    }

    /**
     * @param array<array-key, mixed> $bindings The values of the condition's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function orWhereRaw(string $sql, array $bindings = []): self
    {
        return new self($this->database, $this->parts->withWhere('OR', new Expression($sql, $bindings)));
    }

    /**
     * Join a table on two columns, join('orders', 'orders.user_id', '=', 'users.id'), or on the condition that a
     * callback builds, join('orders', fn (JoinClause $join) => $join->on(...)->where(...)).
     *
     * @param Closure(JoinClause): JoinClause|string|Expression $first
     *
     * @throws InvalidArgumentException When the table or the condition is not accepted
     */
    public function join(
        string                    $table,
        Closure|string|Expression $first,
        ?string                   $operator = null,
        string|Expression|null    $second = null,
    ): self
    {
        return new self($this->database, $this->parts->withJoin(Join::of(
            'INNER JOIN',
            new Expression(Identifier::table($table, null)[0]),
            $first,
            $operator,
            $second,
        )));
    }

    /**
     * @param Closure(JoinClause): JoinClause|string|Expression $first
     *
     * @throws InvalidArgumentException When the table or the condition is not accepted
     */
    public function leftJoin(
        string                    $table,
        Closure|string|Expression $first,
        ?string                   $operator = null,
        string|Expression|null    $second = null,
    ): self
    {
        return new self($this->database, $this->parts->withJoin(Join::of(
            'LEFT JOIN',
            new Expression(Identifier::table($table, null)[0]),
            $first,
            $operator,
            $second,
        )));
    }

    /**
     * @param Closure(JoinClause): JoinClause|string|Expression $first
     *
     * @throws InvalidArgumentException When the table or the condition is not accepted
     */
    public function rightJoin(
        string                    $table,
        Closure|string|Expression $first,
        ?string                   $operator = null,
        string|Expression|null    $second = null,
    ): self
    {
        return new self($this->database, $this->parts->withJoin(Join::of(
            'RIGHT JOIN',
            new Expression(Identifier::table($table, null)[0]),
            $first,
            $operator,
            $second,
        )));
    }

    /** @throws InvalidArgumentException When the table is not accepted */
    public function crossJoin(string $table): self
    {
        return new self(
            $this->database,
            $this->parts->withJoin(new Expression('CROSS JOIN ' . Identifier::table($table, null)[0])),
        );
    }

    /**
     * Join the rows of another query as a derived table with the alias.
     *
     * @param Closure(JoinClause): JoinClause|string|Expression $first
     *
     * @throws InvalidArgumentException When the alias or the condition is not accepted
     */
    public function joinSub(
        self                      $query,
        string                    $alias,
        Closure|string|Expression $first,
        ?string                   $operator = null,
        string|Expression|null    $second = null,
    ): self
    {
        return new self($this->database, $this->parts->withJoin(Join::of(
            'INNER JOIN',
            Fragments::join(' ', Value::of($query), 'AS', Identifier::name($alias)),
            $first,
            $operator,
            $second,
        )));
    }

    /**
     * @param Closure(JoinClause): JoinClause|string|Expression $first
     *
     * @throws InvalidArgumentException When the alias or the condition is not accepted
     */
    public function leftJoinSub(
        self                      $query,
        string                    $alias,
        Closure|string|Expression $first,
        ?string                   $operator = null,
        string|Expression|null    $second = null,
    ): self
    {
        return new self($this->database, $this->parts->withJoin(Join::of(
            'LEFT JOIN',
            Fragments::join(' ', Value::of($query), 'AS', Identifier::name($alias)),
            $first,
            $operator,
            $second,
        )));
    }

    /** @throws InvalidArgumentException When a column is not accepted */
    public function groupBy(string|Expression ...$columns): self
    {
        return new self($this->database, $this->parts->withGroups(array_values(array_map(Column::of(...), $columns))));
    }

    /**
     * Add a HAVING condition after AND, in the forms of where() without a callback; the column may be an alias of the
     * selection or an Expression such as Expression::raw('COUNT(*)').
     *
     * @throws InvalidArgumentException When the column, the operator, or the value is not accepted
     */
    public function having(string|Expression $column, mixed $operator = null, mixed $value = null): self
    {
        return new self(
            $this->database,
            $this->parts->withHaving('AND', Condition::compare($column, $operator, $value, 3 === func_num_args())),
        );
    }

    /** @throws InvalidArgumentException When the column, the operator, or the value is not accepted */
    public function orHaving(string|Expression $column, mixed $operator = null, mixed $value = null): self
    {
        return new self(
            $this->database,
            $this->parts->withHaving('OR', Condition::compare($column, $operator, $value, 3 === func_num_args())),
        );
    }

    /**
     * @param array<array-key, mixed> $bindings The values of the condition's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function havingRaw(string $sql, array $bindings = []): self
    {
        return new self($this->database, $this->parts->withHaving('AND', new Expression($sql, $bindings)));
    }

    /**
     * @param array<array-key, mixed> $bindings The values of the condition's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function orHavingRaw(string $sql, array $bindings = []): self
    {
        return new self($this->database, $this->parts->withHaving('OR', new Expression($sql, $bindings)));
    }

    /** @throws InvalidArgumentException When the column is not accepted, or the direction is neither ASC nor DESC */
    public function orderBy(string|Expression $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper($direction);

        if ('ASC' !== $direction && 'DESC' !== $direction) {
            throw new InvalidArgumentException('A MySQL order direction must be ASC or DESC.');
        }

        return new self(
            $this->database,
            $this->parts->withOrder(Fragments::join(' ', Column::of($column), $direction)),
        );
    }

    /** @throws InvalidArgumentException When the column is not accepted */
    public function orderByDesc(string|Expression $column): self
    {
        return new self($this->database, $this->parts->withOrder(Fragments::join(' ', Column::of($column), 'DESC')));
    }

    /**
     * @param array<array-key, mixed> $bindings The values of the ordering's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function orderByRaw(string $sql, array $bindings = []): self
    {
        return new self($this->database, $this->parts->withOrder(new Expression($sql, $bindings)));
    }

    /**
     * @param int|null $limit The most rows to return; null for no limit
     *
     * @throws InvalidArgumentException When the limit is negative
     */
    public function limit(?int $limit): self
    {
        if (null !== $limit && 0 > $limit) {
            throw new InvalidArgumentException('A MySQL query limit must not be negative.');
        }

        return new self($this->database, $this->parts->withLimit($limit));
    }

    /**
     * @param int|null $offset The rows to skip, which MySQL allows only with a limit; null for none
     *
     * @throws InvalidArgumentException When the offset is negative
     */
    public function offset(?int $offset): self
    {
        if (null !== $offset && 0 > $offset) {
            throw new InvalidArgumentException('A MySQL query offset must not be negative.');
        }

        return new self($this->database, $this->parts->withOffset($offset));
    }

    /**
     * Unite the rows with another query's, without duplicates. Each query keeps its own ORDER BY and LIMIT; order or
     * limit the united rows through fromSub().
     */
    public function union(self $query): self
    {
        return new self(
            $this->database,
            $this->parts->withUnion(false, new Expression($query->toSql(), $query->bindings())),
        );
    }

    /** Unite the rows with another query's, duplicates included. */
    public function unionAll(self $query): self
    {
        return new self(
            $this->database,
            $this->parts->withUnion(true, new Expression($query->toSql(), $query->bindings())),
        );
    }

    /** Lock the rows read for writing until the transaction ends: FOR UPDATE. */
    public function lockForUpdate(): self
    {
        return new self($this->database, $this->parts->withLock('FOR UPDATE'));
    }

    /** Lock the rows read against writes by others until the transaction ends: FOR SHARE. */
    public function sharedLock(): self
    {
        return new self($this->database, $this->parts->withLock('FOR SHARE'));
    }

    /**
     * Leave out the rows that another transaction locked instead of waiting for them: SKIP LOCKED.
     *
     * @throws LogicException When the query locks no rows
     */
    public function skipLocked(): self
    {
        if (null === $this->parts->lock) {
            throw new LogicException('skipLocked() and noWait() need lockForUpdate() or sharedLock() first.');
        }

        return new self($this->database, $this->parts->withLockOption('SKIP LOCKED'));
    }

    /**
     * Fail at once when another transaction locked a row instead of waiting for it: NOWAIT.
     *
     * @throws LogicException When the query locks no rows
     */
    public function noWait(): self
    {
        if (null === $this->parts->lock) {
            throw new LogicException('skipLocked() and noWait() need lockForUpdate() or sharedLock() first.');
        }

        return new self($this->database, $this->parts->withLockOption('NOWAIT'));
    }

    /** Allow update(), increment(), decrement(), and delete() without a condition, for every row of the table. */
    public function all(): self
    {
        return new self($this->database, $this->parts->withUnconditioned());
    }

    /**
     * @param float|null $timeout Seconds that each statement of this query may take instead of the item's timeout;
     *                            null keeps the item's
     */
    public function timeout(?float $timeout): self
    {
        return new self($this->database, $this->parts->withTimeout($timeout));
    }

    /**
     * @return list<array<string, mixed>> Every row
     *
     * @throws LogicException      When the query cannot be written
     * @throws MysqlQueryException When the statement fails or takes longer than its timeout
     */
    public function get(): array
    {
        $statement = SelectCompiler::of($this->parts);

        return $this->database->select($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return array<string, mixed>|null The first row, or null when there is none
     *
     * @throws LogicException      When the query cannot be written
     * @throws MysqlQueryException When the statement fails or takes longer than its timeout
     */
    public function first(): ?array
    {
        $statement = SelectCompiler::of($this->parts->withLimit(1));

        return $this->database->selectOne($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return mixed The column of the first row, or null when there is no row
     *
     * @throws InvalidArgumentException When the column is not accepted
     * @throws LogicException           When the query cannot be written
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function value(string|Expression $column): mixed
    {
        $statement = SelectCompiler::of($this->parts->withColumns([
            Column::of($column),
        ])->withLimit(1));

        return $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return array<array-key, mixed> The column of every row, as a list, or keyed by the key column when one is given
     *
     * @throws InvalidArgumentException When a column is not accepted
     * @throws LogicException           When the query cannot be written
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function pluck(string|Expression $column, string|Expression|null $key = null): array
    {
        $columns = null === $key
            ? [
                Column::of($column),
            ]
            : [
                Column::of($column),
                Column::of($key),
            ];
        $statement = SelectCompiler::of($this->parts->withColumns($columns));
        $values = [];

        foreach ($this->database->select($statement->sql, $statement->bindings, $this->parts->timeout) as $row) {
            $row = array_values($row);

            if (null === $key) {
                $values[] = $row[0];
            } else {
                $values[$row[1]] = $row[0];
            }
        }

        return $values;
    }

    /**
     * @throws LogicException      When the query cannot be written
     * @throws MysqlQueryException When the statement fails or takes longer than its timeout
     */
    public function exists(): bool
    {
        $statement = AggregateCompiler::exists($this->parts);

        return 1 === (int) $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return int The number of rows that the query returns
     *
     * @throws LogicException      When the query cannot be written
     * @throws MysqlQueryException When the statement fails or takes longer than its timeout
     */
    public function count(): int
    {
        $statement = AggregateCompiler::count($this->parts);

        return (int) $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return int|float|string|null The largest value as MySQL returns it, such as a DECIMAL as a string; null without
     *                               rows
     *
     * @throws InvalidArgumentException When the column is not accepted
     * @throws LogicException           When DISTINCT, GROUP BY, HAVING, UNION, LIMIT, or OFFSET shape the rows
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function max(string|Expression $column): int|float|string|null
    {
        $statement = AggregateCompiler::aggregate($this->parts, 'MAX', $column);

        return $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return int|float|string|null The smallest value as MySQL returns it; null without rows
     *
     * @throws InvalidArgumentException When the column is not accepted
     * @throws LogicException           When DISTINCT, GROUP BY, HAVING, UNION, LIMIT, or OFFSET shape the rows
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function min(string|Expression $column): int|float|string|null
    {
        $statement = AggregateCompiler::aggregate($this->parts, 'MIN', $column);

        return $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return int|float|string|null The sum as MySQL returns it, a DECIMAL as a string for integer and DECIMAL columns;
     *                               null without rows
     *
     * @throws InvalidArgumentException When the column is not accepted
     * @throws LogicException           When DISTINCT, GROUP BY, HAVING, UNION, LIMIT, or OFFSET shape the rows
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function sum(string|Expression $column): int|float|string|null
    {
        $statement = AggregateCompiler::aggregate($this->parts, 'SUM', $column);

        return $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return int|float|string|null The average as MySQL returns it, a DECIMAL as a string for integer and DECIMAL
     *                               columns; null without rows
     *
     * @throws InvalidArgumentException When the column is not accepted
     * @throws LogicException           When DISTINCT, GROUP BY, HAVING, UNION, LIMIT, or OFFSET shape the rows
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function avg(string|Expression $column): int|float|string|null
    {
        $statement = AggregateCompiler::aggregate($this->parts, 'AVG', $column);

        return $this->database->scalar($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Read one page of the rows and count the rows of all pages, in two statements.
     *
     * @param int $perPage The number of rows a page holds, at least 1
     * @param int $page    The page's number, from 1
     *
     * @throws InvalidArgumentException When the page size or number is below 1
     * @throws LogicException           When the query has a limit or an offset, which pagination sets
     * @throws MysqlQueryException      When a statement fails or takes longer than its timeout
     */
    public function paginate(int $perPage, int $page = 1): Page
    {
        if (1 > $perPage || 1 > $page) {
            throw new InvalidArgumentException('A page size and a page number must be at least 1.');
        }

        if (null !== $this->parts->limit || null !== $this->parts->offset) {
            throw new LogicException('paginate() limits the query itself; leave out limit() and offset().');
        }

        $count = AggregateCompiler::count($this->parts);
        $total = (int) $this->database->scalar($count->sql, $count->bindings, $this->parts->timeout);
        $statement = SelectCompiler::of($this->parts->withLimit($perPage)->withOffset(($page - 1) * $perPage));
        $items = $this->database->select($statement->sql, $statement->bindings, $this->parts->timeout);

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * Pass the rows to the callback in chunks ordered by a unique, increasing key column, each chunk read by its own
     * statement after the last key of the one before, until the rows end or the callback returns false. The query must
     * be neither ordered nor limited.
     *
     * @param callable(non-empty-list<array<string, mixed>>): (bool|void) $callback
     * @param string                                                      $column   The key column, such as id or
     *                                                                              orders.id
     * @param string|null                                                 $key      The key's name in a row; null takes
     *                                                                              the column's name after its table
     *
     * @return bool Whether every chunk was passed, false when the callback stopped it
     *
     * @throws InvalidArgumentException When the size is below 1, or the column is not accepted
     * @throws LogicException           When the query is ordered or limited, or a row lacks the key
     * @throws MysqlQueryException      When a statement fails or takes longer than its timeout
     */
    public function chunkById(int $size, callable $callback, string $column = 'id', ?string $key = null): bool
    {
        foreach (IdChunks::of($this->database, $this->parts, $size, $column, $key) as $rows) {
            if (false === $callback($rows)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Yield the rows one by one, read in chunks as chunkById() reads them, so that only one chunk is held at a time.
     * The checks of chunkById() run when the first row is requested.
     *
     * @param string      $column The key column, such as id or orders.id
     * @param string|null $key    The key's name in a row; null takes the column's name after its table
     *
     * @return Generator<int, array<string, mixed>>
     *
     * @throws InvalidArgumentException When the size is below 1, or the column is not accepted
     * @throws LogicException           When the query is ordered or limited, or a row lacks the key
     * @throws MysqlQueryException      When a statement fails or takes longer than its timeout
     */
    public function lazyById(int $size = 1000, string $column = 'id', ?string $key = null): Generator
    {
        foreach (IdChunks::of($this->database, $this->parts, $size, $column, $key) as $rows) {
            foreach ($rows as $row) {
                yield $row;
            }
        }
    }

    /**
     * Insert one row keyed by column, or a list of such rows with the same columns.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return int The number of rows inserted
     *
     * @throws InvalidArgumentException When the rows are not accepted
     * @throws LogicException           When the query has no table
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function insert(array $rows): int
    {
        $statement = InsertCompiler::insert($this->parts, $rows, false);

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Insert one row keyed by column.
     *
     * @param array<string, mixed> $row
     *
     * @return string The AUTO_INCREMENT value that MySQL generated for the row, or 0 when it generated none
     *
     * @throws InvalidArgumentException When the row is not one row keyed by column
     * @throws LogicException           When the query has no table
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function insertGetId(array $row): string
    {
        if (array_is_list($row)) {
            throw new InvalidArgumentException('insertGetId() inserts one row keyed by column.');
        }

        $statement = InsertCompiler::insert($this->parts, $row, false);
        $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);

        return $this->database->lastInsertId();
    }

    /**
     * Insert the rows, leaving out those that would repeat a unique key: INSERT IGNORE, which also turns other errors
     * of a row, such as a value out of range, into warnings.
     *
     * @param array<array-key, mixed> $rows One row keyed by column, or a list of such rows
     *
     * @return int The number of rows inserted
     *
     * @throws InvalidArgumentException When the rows are not accepted
     * @throws LogicException           When the query has no table
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function insertIgnore(array $rows): int
    {
        $statement = InsertCompiler::insert($this->parts, $rows, true);

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Insert the rows of another query into these columns.
     *
     * @param list<string> $columns
     *
     * @return int The number of rows inserted
     *
     * @throws InvalidArgumentException When there is no column, or a column is no plain name
     * @throws LogicException           When the query has no table
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function insertUsing(array $columns, self $query): int
    {
        $statement = InsertCompiler::using($this->parts, $columns, new Expression($query->toSql(), $query->bindings()));

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Insert the rows, and update the row whose primary or unique key a row repeats: INSERT ... ON DUPLICATE KEY
     * UPDATE, with the inserted row as an alias. MySQL checks every unique key of the table, so no key is named.
     *
     * In an Expression of the update, an unqualified column is the row's current value, as in update(), and
     * `new_<column>` is the value that the statement inserts for that column, each row its own: `total + new_total`
     * adds every row's inserted total. In a table that also has a column named `new_<column>`, MySQL refuses the
     * ambiguous name; write the inserted value as `superkernel_row.new_<column>` there.
     *
     * @param array<array-key, mixed>      $rows   One row keyed by column, or a list of such rows
     * @param array<array-key, mixed>|null $update The columns to update: a column name takes the inserted value, and a
     *                                             value keyed by its column, or an Expression, sets that value; null
     *                                             updates every inserted column
     *
     * @return int The rows affected, as MySQL counts them: 1 for each inserted row, 2 for each updated one, and 0 for
     *             one that already held the values
     *
     * @throws InvalidArgumentException When the rows or the update are not accepted
     * @throws LogicException           When the query has no table
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function upsert(array $rows, ?array $update = null): int
    {
        $statement = InsertCompiler::upsert($this->parts, $rows, $update);

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Set values, Expressions, or subqueries keyed by column in the rows that the conditions select.
     *
     * @param array<string, mixed> $values
     *
     * @return int The number of rows that changed; a row that already held the values does not count
     *
     * @throws InvalidArgumentException When the values are not accepted
     * @throws LogicException           When the query has no table, or no condition and all() was not called
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function update(array $values): int
    {
        $statement = WriteCompiler::update($this->parts, Assignment::of($values));

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Add the amount to the column in the rows that the conditions select, and set the extra values.
     *
     * @param array<string, mixed> $extra Further values keyed by column
     *
     * @return int The number of rows that changed
     *
     * @throws InvalidArgumentException When the column or the extra values are not accepted
     * @throws LogicException           When the query has no table, or no condition and all() was not called
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function increment(string|Expression $column, int|float $amount = 1, array $extra = []): int
    {
        $statement = WriteCompiler::update($this->parts, Fragments::join(
            ', ',
            Fragments::join(' ', Column::of($column), '=', Column::of($column), '+', Value::of($amount)),
            [] === $extra ? null : Assignment::of($extra),
        ));

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Subtract the amount from the column in the rows that the conditions select, and set the extra values.
     *
     * @param array<string, mixed> $extra Further values keyed by column
     *
     * @return int The number of rows that changed
     *
     * @throws InvalidArgumentException When the column or the extra values are not accepted
     * @throws LogicException           When the query has no table, or no condition and all() was not called
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function decrement(string|Expression $column, int|float $amount = 1, array $extra = []): int
    {
        $statement = WriteCompiler::update($this->parts, Fragments::join(
            ', ',
            Fragments::join(' ', Column::of($column), '=', Column::of($column), '-', Value::of($amount)),
            [] === $extra ? null : Assignment::of($extra),
        ));

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * Delete the rows that the conditions select; with joins, the rows of the query's table or alias.
     *
     * @return int The number of rows deleted
     *
     * @throws LogicException      When the query has no table, or no condition and all() was not called
     * @throws MysqlQueryException When the statement fails or takes longer than its timeout
     */
    public function delete(): int
    {
        $statement = WriteCompiler::delete($this->parts);

        return $this->database->execute($statement->sql, $statement->bindings, $this->parts->timeout);
    }

    /**
     * @return string The SELECT that get() runs, with ? placeholders
     *
     * @throws LogicException When the query cannot be written
     */
    public function toSql(): string
    {
        return SelectCompiler::of($this->parts)->sql;
    }

    /**
     * @return list<mixed> The values of the SELECT's placeholders, in order
     *
     * @throws LogicException When the query cannot be written
     */
    public function bindings(): array
    {
        return SelectCompiler::of($this->parts)->bindings;
    }
}
