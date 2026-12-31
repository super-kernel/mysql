<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use Closure;
use InvalidArgumentException;
use SuperKernel\Mysql\Query\Expression;
use SuperKernel\Mysql\Query\JoinClause;

/**
 * Writes a join of a table or a derived table with its condition.
 *
 * @internal
 */
final class Join
{
    /**
     * @param string                                            $type  INNER JOIN, LEFT JOIN, or RIGHT JOIN
     * @param Expression                                        $table The joined table or derived table with its alias
     * @param Closure(JoinClause): JoinClause|string|Expression $first A callback that builds the condition, or the
     *                                                                 first column compared
     *
     * @throws InvalidArgumentException When the condition is missing or not accepted
     */
    public static function of(
        string                    $type,
        Expression                $table,
        Closure|string|Expression $first,
        ?string                   $operator,
        string|Expression|null    $second,
    ): Expression
    {
        if (!$first instanceof Closure) {
            if (null === $operator || null === $second) {
                throw new InvalidArgumentException(
                    'A MySQL join on a column needs an operator and a second column, or a callback that builds its'
                    . ' condition.',
                );
            }

            return Fragments::join(' ', $type, $table, 'ON', Condition::columns($first, $operator, $second));
        }

        $clause = $first(new JoinClause());

        if (!$clause instanceof JoinClause || '' === $clause->toSql()) {
            throw new InvalidArgumentException(
                'A join callback must return the JoinClause that it built, with at least one condition; use'
                . ' crossJoin() for a join without one.',
            );
        }

        return Fragments::join(' ', $type, $table, 'ON', new Expression($clause->toSql(), $clause->bindings()));
    }
}
