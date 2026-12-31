<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;
use SuperKernel\Mysql\Query\Expression;

use function array_is_list;

/**
 * Writes the assignments of an UPDATE: each column set to a bound value, an Expression, or a subquery.
 *
 * @internal
 */
final class Assignment
{
    /**
     * @param array<array-key, mixed> $values Values keyed by column
     *
     * @throws InvalidArgumentException When no value is keyed by a column, or a column is not accepted
     */
    public static function of(array $values): Expression
    {
        if ([] === $values || array_is_list($values)) {
            throw new InvalidArgumentException('A MySQL update needs values keyed by column.');
        }

        $assignments = [];

        foreach ($values as $column => $value) {
            $assignments[] = Fragments::join(' = ', Column::of((string) $column), Value::of($value));
        }

        return Fragments::join(', ', ...$assignments);
    }
}
