<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use LogicException;

/**
 * Refuses a write without a table, and an update or a delete without a condition unless it is meant for every row.
 *
 * @internal
 */
final class Target
{
    /**
     * @return string The quoted table
     *
     * @throws LogicException When the query reads from a derived table or from no table
     */
    public static function table(QueryParts $parts): string
    {
        return $parts->table ?? throw new LogicException(
            'A MySQL insert, update, or delete needs a table; a query from a derived table or from none writes'
            . ' nothing.',
        );
    }

    /**
     * @return string The quoted table
     *
     * @throws LogicException When the query has no table or no condition and all() was not called
     */
    public static function conditioned(QueryParts $parts): string
    {
        if ([] === $parts->wheres && !$parts->unconditioned) {
            throw new LogicException('A MySQL update or delete without a condition needs ->all().');
        }

        return $parts->table ?? throw new LogicException(
            'A MySQL insert, update, or delete needs a table; a query from a derived table or from none writes'
            . ' nothing.',
        );
    }
}
