<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;
use SuperKernel\Mysql\Query\Expression;

use function array_diff_key;
use function array_flip;
use function array_is_list;
use function array_keys;
use function count;
use function implode;
use function is_array;

/**
 * Writes the column list and the VALUES rows of an INSERT.
 *
 * @internal
 */
final class RowValues
{
    /**
     * @param array<array-key, mixed> $rows One row of values keyed by column, or a list of such rows with the same
     *                                      columns in any order
     *
     * @return array{list<string>, Expression} The quoted columns, and the rows as `(?, ?), (?, ?)` with their bindings
     *
     * @throws InvalidArgumentException When there is no row, a row holds no values keyed by column, the rows differ in
     *                                  their columns, or a column is no plain name
     */
    public static function of(array $rows): array
    {
        if ([] === $rows) {
            throw new InvalidArgumentException('A MySQL insert needs at least one row.');
        }

        if (!array_is_list($rows)) {
            $rows = [
                $rows,
            ];
        }

        $columns = null;
        $tuples = [];

        foreach ($rows as $row) {
            if (!is_array($row) || [] === $row || array_is_list($row)) {
                throw new InvalidArgumentException('Each row of a MySQL insert must hold values keyed by column.');
            }

            $columns ??= array_keys($row);

            if (count($row) !== count($columns) || [] !== array_diff_key($row, array_flip($columns))) {
                throw new InvalidArgumentException('Every row of a MySQL insert must have the same columns.');
            }

            $values = [];

            foreach ($columns as $column) {
                $values[] = Value::of($row[$column]);
            }

            $tuples[] = Fragments::join('', '(', Fragments::join(', ', ...$values), ')');
        }

        $quoted = [];

        foreach ($columns as $column) {
            $quoted[] = Identifier::name((string) $column);
        }

        return [
            $quoted,
            Fragments::join(', ', ...$tuples),
        ];
    }

    /** @param list<string> $columns Quoted columns */
    public static function columnList(array $columns): string
    {
        return '(' . implode(', ', $columns) . ')';
    }
}
