<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use InvalidArgumentException;
use SuperKernel\Mysql\Constants\ColumnType;
use SuperKernel\Mysql\Exception\EntityMappingException;

use function array_fill;
use function array_is_list;
use function array_key_first;
use function array_keys;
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
     * PHP stores a numeric string key as an int, so each key is cast back to the name that was given, which then
     * names no property.
     *
     * @param array<string, mixed> $criteria Values keyed by property name
     *
     * @return array{string, list<mixed>} The clause, empty without criteria, and its bindings
     *
     * @throws EntityMappingException   When a criterion names an unmapped or a JSON property
     * @throws InvalidArgumentException When an IN criterion is not a list, or a value does not suit its column
     *
     * @noinspection PhpCastIsUnnecessaryInspection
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

                continue;
            }

            if (!is_array($value)) {
                $conditions[] = $name . ' = ?';
                $bindings[] = ColumnValues::toCriterion($column, $value);

                continue;
            }

            if (!array_is_list($value)) {
                throw new InvalidArgumentException(sprintf('The IN criterion for %s must be a list.', $property));
            }

            // IN never matches NULL, so a null in the list becomes an IS NULL alternative.
            $items = [];
            $alternatives = [];

            foreach ($value as $item) {
                if (null === $item) {
                    $alternatives[$name . ' IS NULL'] = true;
                } else {
                    $items[] = ColumnValues::toCriterion($column, $item);
                }
            }

            if ([] !== $items) {
                $alternatives = [
                    $name . ' IN (' . implode(', ', array_fill(0, count($items), '?')) . ')' => true,
                ] + $alternatives;

                foreach ($items as $item) {
                    $bindings[] = $item;
                }
            }

            $conditions[] = match (count($alternatives)) {
                0       => 'FALSE',
                1       => array_key_first($alternatives),
                default => '(' . implode(' OR ', array_keys($alternatives)) . ')',
            };
        }

        return [
            [] === $conditions ? '' : ' WHERE ' . implode(' AND ', $conditions),
            $bindings,
        ];
    }
}
