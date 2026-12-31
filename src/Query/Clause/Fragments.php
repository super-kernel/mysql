<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use SuperKernel\Mysql\Query\Expression;

use function implode;

/**
 * Joins pieces of SQL, some with bindings, into one expression whose bindings follow the order of its text.
 *
 * @internal
 */
final class Fragments
{
    /** Join the pieces with the glue; a null piece is left out. */
    public static function join(string $glue, Expression|string|null ...$pieces): Expression
    {
        $sql = [];
        $bindings = [];

        foreach ($pieces as $piece) {
            if (null === $piece) {
                continue;
            }

            if ($piece instanceof Expression) {
                $sql[] = $piece->sql;

                foreach ($piece->bindings as $binding) {
                    $bindings[] = $binding;
                }

                continue;
            }

            $sql[] = $piece;
        }

        return new Expression(implode($glue, $sql), $bindings);
    }
}
