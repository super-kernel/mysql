<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;
use SuperKernel\Mysql\Query\Expression;

/**
 * Holds the clauses of one query, each written as SQL with its bindings when it is added. Every change returns a copy,
 * so a query that others build on never changes.
 *
 * @internal
 */
final class QueryParts
{
    /** The table or derived table after FROM; null for a query without one */
    public private(set) ?Expression $from = null;

    /** The quoted table that an insert names; null when FROM holds a derived table or nothing */
    public private(set) ?string $table = null;

    /** The quoted alias, or else the table, that a delete with joins names; null without a table */
    public private(set) ?string $target = null;

    /** @var list<Expression> The selected columns; none selects every column */
    public private(set) array $columns = [];

    public private(set) bool $distinct = false;

    /** @var list<Expression> Each join clause, with its type and condition */
    public private(set) array $joins = [];

    /** @var list<array{string, Expression}> Each WHERE condition after AND or OR */
    public private(set) array $wheres = [];

    /** @var list<Expression> */
    public private(set) array $groups = [];

    /** @var list<array{string, Expression}> Each HAVING condition after AND or OR */
    public private(set) array $havings = [];

    /** @var list<Expression> Each ordering with its direction */
    public private(set) array $orders = [];

    public private(set) ?int $limit = null;

    public private(set) ?int $offset = null;

    /** @var list<array{bool, Expression}> Each query to unite with, and whether UNION ALL keeps duplicates */
    public private(set) array $unions = [];

    /** FOR UPDATE or FOR SHARE; null for a read that locks nothing */
    public private(set) ?string $lock = null;

    /** SKIP LOCKED or NOWAIT; null to wait for locked rows */
    public private(set) ?string $lockOption = null;

    /** Whether an update or a delete may run without a condition */
    public private(set) bool $unconditioned = false;

    /** Seconds that a statement may take instead of the item's timeout */
    public private(set) ?float $timeout = null;

    public function withFrom(Expression $from, ?string $table, ?string $target): self
    {
        $parts = clone $this;
        $parts->from = $from;
        $parts->table = $table;
        $parts->target = $target;

        return $parts;
    }

    /** @param list<Expression> $columns */
    public function withColumns(array $columns): self
    {
        $parts = clone $this;
        $parts->columns = $columns;

        return $parts;
    }

    /** @param list<Expression> $columns */
    public function withAddedColumns(array $columns): self
    {
        $parts = clone $this;

        foreach ($columns as $column) {
            $parts->columns[] = $column;
        }

        return $parts;
    }

    public function withDistinct(bool $distinct): self
    {
        $parts = clone $this;
        $parts->distinct = $distinct;

        return $parts;
    }

    public function withJoin(Expression $join): self
    {
        $parts = clone $this;
        $parts->joins[] = $join;

        return $parts;
    }

    public function withWhere(string $boolean, Expression $condition): self
    {
        $parts = clone $this;
        $parts->wheres[] = [
            $boolean,
            $condition,
        ];

        return $parts;
    }

    /**
     * Put the conditions so far into one group, so that a condition added after them with AND restricts them all.
     *
     * @throws InvalidArgumentException When there is no condition
     */
    public function withGroupedWheres(): self
    {
        $parts = clone $this;
        $parts->wheres = [
            [
                'AND',
                Condition::group($this->wheres),
            ],
        ];

        return $parts;
    }

    /** @param list<Expression> $groups */
    public function withGroups(array $groups): self
    {
        $parts = clone $this;

        foreach ($groups as $group) {
            $parts->groups[] = $group;
        }

        return $parts;
    }

    public function withHaving(string $boolean, Expression $condition): self
    {
        $parts = clone $this;
        $parts->havings[] = [
            $boolean,
            $condition,
        ];

        return $parts;
    }

    public function withOrder(Expression $order): self
    {
        $parts = clone $this;
        $parts->orders[] = $order;

        return $parts;
    }

    public function withoutOrders(): self
    {
        $parts = clone $this;
        $parts->orders = [];

        return $parts;
    }

    public function withLimit(?int $limit): self
    {
        $parts = clone $this;
        $parts->limit = $limit;

        return $parts;
    }

    public function withOffset(?int $offset): self
    {
        $parts = clone $this;
        $parts->offset = $offset;

        return $parts;
    }

    public function withUnion(bool $all, Expression $query): self
    {
        $parts = clone $this;
        $parts->unions[] = [
            $all,
            $query,
        ];

        return $parts;
    }

    public function withLock(string $lock): self
    {
        $parts = clone $this;
        $parts->lock = $lock;

        return $parts;
    }

    public function withLockOption(string $option): self
    {
        $parts = clone $this;
        $parts->lockOption = $option;

        return $parts;
    }

    public function withUnconditioned(): self
    {
        $parts = clone $this;
        $parts->unconditioned = true;

        return $parts;
    }

    public function withTimeout(?float $timeout): self
    {
        $parts = clone $this;
        $parts->timeout = $timeout;

        return $parts;
    }
}
