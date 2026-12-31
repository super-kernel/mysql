<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Compiler;

use LogicException;
use SuperKernel\Mysql\Query\Clause\Fragments;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Clause\Target;
use SuperKernel\Mysql\Query\Expression;

/**
 * Writes an UPDATE or a DELETE of the rows that the query's table, joins, and conditions select.
 *
 * @internal
 */
final class WriteCompiler
{
    /**
     * @param Expression $assignments The SET list
     *
     * @throws LogicException When the query has no table, or no condition and all() was not called
     */
    public static function update(QueryParts $parts, Expression $assignments): Expression
    {
        Target::conditioned($parts);

        return Fragments::join(
            ' ',
            'UPDATE',
            $parts->from,
            ...$parts->joins,
            ...[
                'SET',
                $assignments,
                Filter::where($parts),
                Filter::orderAndLimit($parts),
            ],
        );
    }

    /** @throws LogicException When the query has no table, or no condition and all() was not called */
    public static function delete(QueryParts $parts): Expression
    {
        Target::conditioned($parts);

        return Fragments::join(
            ' ',
            [] === $parts->joins ? 'DELETE FROM' : 'DELETE ' . $parts->target . ' FROM',
            $parts->from,
            ...$parts->joins,
            ...[
                Filter::where($parts),
                Filter::orderAndLimit($parts),
            ],
        );
    }
}
