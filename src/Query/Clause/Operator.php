<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;

use function get_debug_type;
use function in_array;
use function is_string;
use function preg_replace;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * Accepts only the comparison operators that the query builder writes.
 *
 * @internal
 */
final class Operator
{
    /** @throws InvalidArgumentException When the operator is not one of =, <>, !=, <, <=, >, >=, <=>, LIKE, NOT LIKE */
    public static function of(mixed $operator): string
    {
        $normalized = is_string($operator) ? strtoupper((string) preg_replace('/\s+/', ' ', trim($operator))) : null;

        if (!in_array($normalized, [
            '=',
            '<>',
            '!=',
            '<',
            '<=',
            '>',
            '>=',
            '<=>',
            'LIKE',
            'NOT LIKE',
        ], true)) {
            throw new InvalidArgumentException(sprintf(
                'A MySQL comparison operator must be one of =, <>, !=, <, <=, >, >=, <=>, LIKE, and NOT LIKE; %s was'
                . ' given.',
                is_string($operator) ? '"' . $operator . '"' : get_debug_type($operator),
            ));
        }

        return $normalized;
    }
}
