<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use DateTimeZone;
use SuperKernel\Mysql\Exception\EntityMappingException;

use function array_all;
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
     * Create the entity without its constructor and set each property whose column the row holds. An entity is a
     * class that the application declares, which PHP always creates without its constructor.
     *
     * @param array<string, mixed> $row
     * @param DateTimeZone         $timeZone The zone in which the row's dates are read
     *
     * @throws EntityMappingException When a property cannot hold its column's value
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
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
        return array_all(
            $metadata->columns,
            static fn(ColumnMetadata $column): bool => array_key_exists($column->column, $row),
        );
    }

    /**
     * The entity is an instance of the class that the metadata describes, so reading its properties cannot fail.
     *
     * @param bool $withId Whether to include the id column
     *
     * @return array<string, mixed> The entity's column values keyed by column name
     *
     * @throws EntityMappingException When a column property is not initialized or its value cannot be written
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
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

    /**
     * The entity is an instance of the class that the metadata describes, so reading its id cannot fail.
     *
     * @return mixed The entity's id, or null when the id property is null or not initialized
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    public static function identifier(EntityMetadata $metadata, object $entity): mixed
    {
        $property = $metadata->id->property;

        return $property->isInitialized($entity) ? $property->getValue($entity) : null;
    }
}
