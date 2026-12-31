<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Compiler;

use LogicException;
use SuperKernel\Mysql\Query\Clause\ConditionList;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Expression;

/**
 * Writes a SELECT, and the UNION of the queries united with it.
 *
 * @internal
 */
final class SelectCompiler
{
    /** @throws LogicException When joins have no table to join, or an offset has no limit */
    public static function of(QueryParts $parts): Expression
    {
        if (null === $parts->from && [] !== $parts->joins) {
            throw new LogicException('A MySQL join needs a table in FROM to join.');
        }

        $lock = null === $parts->lockOption ? $parts->lock : $parts->lock . ' ' . $parts->lockOption;
        $select = Fragments::join(
            ' ',
            $parts->distinct ? 'SELECT DISTINCT' : 'SELECT',
            [] === $parts->columns ? '*' : Fragments::join(', ', ...$parts->columns),
            null === $parts->from ? null : Fragments::join(' ', 'FROM', $parts->from, ...$parts->joins),
            Filter::where($parts),
            [] === $parts->groups ? null : Fragments::join(' ', 'GROUP BY', Fragments::join(', ', ...$parts->groups)),
            [] === $parts->havings ? null : Fragments::join(' ', 'HAVING', ConditionList::of($parts->havings)),
            Filter::orderAndLimit($parts),
            $lock,
        );

        if ([] === $parts->unions) {
            return $select;
        }

        // Each query keeps its own ORDER BY and LIMIT inside its parentheses.
        $pieces = [
            Fragments::join('', '(', $select, ')'),
        ];

        foreach ($parts->unions as [$all, $query]) {
            $pieces[] = $all ? 'UNION ALL' : 'UNION';
            $pieces[] = Fragments::join('', '(', $query, ')');
        }

        return Fragments::join(' ', ...$pieces);
    }
}
