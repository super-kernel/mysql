<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use DateTimeZone;
use SuperKernel\Mysql\Exception\EntityMappingException;

use function array_key_exists;
use function sprintf;

/**
 * Moves values between rows and entities: hydrating an entity from a row, and extracting a row from an entity.
 *
 * @internal
 */
final class EntityValues
{
    /**
     * Create the entity without its constructor and set each property whose column the row holds.
     *
     * @param array<string, mixed> $row
     * @param DateTimeZone         $timeZone The zone in which the row's dates are read
     *
     * @throws EntityMappingException When a property cannot hold its column's value
     */
    public static function hydrate(EntityMetadata $metadata, array $row, DateTimeZone $timeZone): object
    {
        $entity = $metadata->class->newInstanceWithoutConstructor();

        foreach ($metadata->columns as $column) {
            if (array_key_exists($column->column, $row)) {
                $column->property->setValue(
                    $entity,
                    ColumnValues::toProperty($column, $row[$column->column], $timeZone),
                );
            }
        }

        return $entity;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return bool Whether the row holds every column that the entity maps
     */
    public static function covers(EntityMetadata $metadata, array $row): bool
    {
        foreach ($metadata->columns as $column) {
            if (!array_key_exists($column->column, $row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param bool $withId Whether to include the id column
     *
     * @return array<string, mixed> The entity's column values keyed by column name
     *
     * @throws EntityMappingException When a column property is not initialized or its value cannot be written
     */
    public static function extract(EntityMetadata $metadata, object $entity, bool $withId): array
    {
        $values = [];

        foreach ($metadata->columns as $column) {
            if (!$withId && $column === $metadata->id) {
                continue;
            }

            if (!$column->property->isInitialized($entity)) {
                throw new EntityMappingException(sprintf(
                    '%s::$%s must be initialized before its row is written.',
                    $metadata->class->getName(),
                    $column->property->getName(),
                ));
            }

            $values[$column->column] = ColumnValues::toDatabase($column, $column->property->getValue($entity));
        }

        return $values;
    }

    /** @return mixed The entity's id, or null when the id property is null or not initialized */
    public static function identifier(EntityMetadata $metadata, object $entity): mixed
    {
        $property = $metadata->id->property;

        return $property->isInitialized($entity) ? $property->getValue($entity) : null;
    }
}
