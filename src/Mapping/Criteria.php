<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use InvalidArgumentException;
use SuperKernel\Mysql\Constants\ColumnType;
use SuperKernel\Mysql\Exception\EntityMappingException;

use function array_fill;
use function array_is_list;
use function count;
use function implode;
use function is_array;
use function sprintf;

/**
 * Turns property criteria into the WHERE clause of an entity query: equality, IS NULL, or IN for a list.
 *
 * @internal
 */
final class Criteria
{
    /**
     * @param array<string, mixed> $criteria Values keyed by property name
     *
     * @return array{string, list<mixed>} The clause, empty without criteria, and its bindings
     *
     * @throws EntityMappingException   When a criterion names an unmapped or a JSON property
     * @throws InvalidArgumentException When an IN criterion is not a list
     */
    public static function where(EntityMetadata $metadata, array $criteria): array
    {
        $conditions = [];
        $bindings = [];

        foreach ($criteria as $property => $value) {
            $column = $metadata->column((string) $property);

            if (ColumnType::Json === $column->type) {
                throw new EntityMappingException(sprintf(
                    'The JSON column %s cannot be a criterion; select it with SQL instead.',
                    $column->column,
                ));
            }

            $name = Identifier::quote($column->column);

            if (null === $value) {
                $conditions[] = $name . ' IS NULL';
            } elseif (!is_array($value)) {
                $conditions[] = $name . ' = ?';
                $bindings[] = $value;
            } elseif ([] === $value) {
                $conditions[] = 'FALSE';
            } elseif (!array_is_list($value)) {
                throw new InvalidArgumentException(sprintf('The IN criterion for %s must be a list.', $property));
            } else {
                $conditions[] = $name . ' IN (' . implode(', ', array_fill(0, count($value), '?')) . ')';

                foreach ($value as $item) {
                    $bindings[] = $item;
                }
            }
        }

        return [
            [] === $conditions ? '' : ' WHERE ' . implode(' AND ', $conditions),
            $bindings,
        ];
    }
}
