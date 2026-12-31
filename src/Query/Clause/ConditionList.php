<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use SuperKernel\Mysql\Query\Expression;

/**
 * Joins conditions with AND and OR, each with the operator that it was added with; the first one's is left out.
 *
 * @internal
 */
final class ConditionList
{
    /** @param non-empty-list<array{string, Expression}> $conditions Each condition after AND or OR */
    public static function of(array $conditions): Expression
    {
        $pieces = [];

        foreach ($conditions as $index => [$boolean, $condition]) {
            $pieces[] = 0 === $index ? $condition : Fragments::join(' ', $boolean, $condition);
        }

        return Fragments::join(' ', ...$pieces);
    }
}
