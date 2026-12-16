<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use InvalidArgumentException;
use SuperKernel\Mysql\Exception\EntityMappingException;

use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function strtoupper;

/**
 * Builds the statements of an entity's table from its mapping, with every value bound.
 *
 * @internal
 */
final class EntitySql
{
    /**
     * PHP stores a numeric string key as an int, so each order key is cast back to the name that was given, which
     * then names no property.
     *
     * @param array<string, mixed>  $criteria Values keyed by property name
     * @param array<string, string> $orderBy  ASC or DESC keyed by property name
     *
     * @return array{string, list<mixed>}
     *
     * @throws EntityMappingException   When a criterion names an unmapped or a JSON property, or an order names an
     *                                  unmapped property
     * @throws InvalidArgumentException When an IN criterion is not a list, or an order direction, the limit, or the
     *                                  offset is invalid
     *
     * @noinspection PhpCastIsUnnecessaryInspection
     */
    public static function select(
        EntityMetadata $metadata,
        array          $criteria,
        array          $orderBy,
        ?int           $limit,
        ?int           $offset,
    ): array
    {
        [$where, $bindings] = Criteria::where($metadata, $criteria);
        $columns = [];

        foreach ($metadata->columns as $column) {
            $columns[] = Identifier::quote($column->column);
        }

        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM ' . Identifier::quote($metadata->table) . $where;
        $orders = [];

        foreach ($orderBy as $property => $direction) {
            $direction = strtoupper($direction);

            if ('ASC' !== $direction && 'DESC' !== $direction) {
                throw new InvalidArgumentException('An order direction must be ASC or DESC.');
            }

            $orders[] = Identifier::quote($metadata->column((string) $property)->column) . ' ' . $direction;
        }

        if ([] !== $orders) {
            $sql .= ' ORDER BY ' . implode(', ', $orders);
        }

        if (null !== $limit) {
            if (0 > $limit) {
                throw new InvalidArgumentException('A limit must not be negative.');
            }

            $sql .= ' LIMIT ?';
            $bindings[] = $limit;
        }

        if (null !== $offset) {
            if (null === $limit || 0 > $offset) {
                throw new InvalidArgumentException('An offset needs a limit and must not be negative.');
            }

            $sql .= ' OFFSET ?';
            $bindings[] = $offset;
        }

        return [
            $sql,
            $bindings,
        ];
    }

    /**
     * @param array<string, mixed> $criteria Values keyed by property name
     *
     * @return array{string, list<mixed>}
     *
     * @throws EntityMappingException   When a criterion names an unmapped or a JSON property
     * @throws InvalidArgumentException When an IN criterion is not a list
     */
    public static function count(EntityMetadata $metadata, array $criteria): array
    {
        [$where, $bindings] = Criteria::where($metadata, $criteria);

        return [
            'SELECT COUNT(*) FROM ' . Identifier::quote($metadata->table) . $where,
            $bindings,
        ];
    }

    /**
     * @param array<string, mixed> $values Values keyed by column name; without any, MySQL uses every default
     *
     * @return array{string, list<mixed>}
     */
    public static function insert(EntityMetadata $metadata, array $values): array
    {
        $columns = array_map(Identifier::quote(...), array_keys($values));

        return [
            'INSERT INTO ' . Identifier::quote($metadata->table) . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')',
            array_values($values),
        ];
    }

    /**
     * @param non-empty-array<string, mixed> $values Values keyed by column name, without the id
     *
     * @return array{string, list<mixed>}
     */
    public static function update(EntityMetadata $metadata, array $values, mixed $id): array
    {
        $assignments = [];

        foreach (array_keys($values) as $column) {
            $assignments[] = Identifier::quote($column) . ' = ?';
        }

        $bindings = array_values($values);
        $bindings[] = $id;

        return [
            'UPDATE ' . Identifier::quote($metadata->table) . ' SET ' . implode(', ', $assignments) . ' WHERE '
            . Identifier::quote($metadata->id->column) . ' = ?',
            $bindings,
        ];
    }

    /** @return array{string, list<mixed>} */
    public static function delete(EntityMetadata $metadata, mixed $id): array
    {
        return [
            'DELETE FROM ' . Identifier::quote($metadata->table) . ' WHERE ' . Identifier::quote($metadata->id->column)
            . ' = ?',
            [
                $id,
            ],
        ];
    }
}
