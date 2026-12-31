<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Compiler;

use LogicException;
use SuperKernel\Mysql\Query\Clause\ConditionList;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Expression;

/**
 * Writes the clauses that reads and writes share: WHERE, and ORDER BY with LIMIT and OFFSET.
 *
 * @internal
 */
final class Filter
{
    public static function where(QueryParts $parts): ?Expression
    {
        return [] === $parts->wheres ? null : Fragments::join(' ', 'WHERE', ConditionList::of($parts->wheres));
    }

    /** @throws LogicException When an offset has no limit, which MySQL needs */
    public static function orderAndLimit(QueryParts $parts): ?Expression
    {
        $pieces = [];

        if ([] !== $parts->orders) {
            $pieces[] = Fragments::join(' ', 'ORDER BY', Fragments::join(', ', ...$parts->orders));
        }

        if (null !== $parts->limit) {
            $pieces[] = new Expression('LIMIT ?', [
                $parts->limit,
            ]);
        }

        if (null !== $parts->offset) {
            if (null === $parts->limit) {
                throw new LogicException('A MySQL query offset needs a limit.');
            }

            $pieces[] = new Expression('OFFSET ?', [
                $parts->offset,
            ]);
        }

        return [] === $pieces ? null : Fragments::join(' ', ...$pieces);
    }
}
