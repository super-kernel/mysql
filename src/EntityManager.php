<?php

declare(strict_types=1);

namespace SuperKernel\Mysql;

use InvalidArgumentException;
use SuperKernel\Attribute\Provider;
use SuperKernel\Contract\ReflectorInterface;
use SuperKernel\Mysql\Exception\EntityMappingException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Mapping\ColumnValues;
use SuperKernel\Mysql\Mapping\EntityMetadataRegistry;
use SuperKernel\Mysql\Mapping\EntitySql;
use SuperKernel\Mysql\Mapping\EntityValues;
use Throwable;

use function sprintf;

/**
 * Reads and writes entities: classes mapped to a table with Table, Column, and Id attributes.
 *
 * Every operation uses the current coroutine's Database of the entity's configuration item, so it takes part in the
 * transaction that is active there. Criteria are values keyed by property name: a value matches with =, null with
 * IS NULL, and a list with IN. Orders are ASC or DESC keyed by property name.
 */
#[Provider(EntityManager::class)]
final readonly class EntityManager
{
    private EntityMetadataRegistry $metadata;

    public function __construct(private MysqlFactory $mysql, ReflectorInterface $reflector)
    {
        $this->metadata = new EntityMetadataRegistry($reflector);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null The entity whose id is the given one, or null when there is none
     *
     * @throws EntityMappingException When the class is not a valid entity or a row cannot be hydrated
     * @throws Throwable              When acquiring the database or running the query fails
     */
    public function find(string $class, int|string $id): ?object
    {
        return $this->findOneBy($class, [
            $this->metadata->get($class)->id->property->getName() => $id,
        ]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>       $class
     * @param array<string, mixed>  $criteria
     * @param array<string, string> $orderBy
     *
     * @return T|null The first matching entity, or null when none matches
     *
     * @throws EntityMappingException When the class is not a valid entity, a criterion is invalid, or a row cannot be
     *                                hydrated
     * @throws Throwable              When acquiring the database or running the query fails
     */
    public function findOneBy(string $class, array $criteria, array $orderBy = []): ?object
    {
        return $this->findBy($class, $criteria, $orderBy, 1)[0] ?? null;
    }

    /**
     * @template T of object
     *
     * @param class-string<T>       $class
     * @param array<string, mixed>  $criteria
     * @param array<string, string> $orderBy
     *
     * @return list<T> Every matching entity
     *
     * @throws EntityMappingException   When the class is not a valid entity, a criterion is invalid, or a row cannot
     *                                  be hydrated
     * @throws InvalidArgumentException When an order direction, the limit, or the offset is invalid
     * @throws Throwable                When acquiring the database or running the query fails
     */
    public function findBy(
        string $class,
        array  $criteria = [],
        array  $orderBy = [],
        ?int   $limit = null,
        ?int   $offset = null,
    ): array
    {
        [$sql, $bindings] = EntitySql::select($this->metadata->get($class), $criteria, $orderBy, $limit, $offset);

        return $this->query($class, $sql, $bindings);
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $criteria
     *
     * @return int The number of matching rows
     *
     * @throws EntityMappingException When the class is not a valid entity or a criterion is invalid
     * @throws Throwable              When acquiring the database or running the query fails
     */
    public function count(string $class, array $criteria = []): int
    {
        $metadata = $this->metadata->get($class);
        [$sql, $bindings] = EntitySql::count($metadata, $criteria);

        return (int) $this->mysql->get($metadata->connection)->scalar($sql, $bindings);
    }

    /**
     * Run SQL on the entity's database and hydrate each row into an entity. Columns that the class maps are set;
     * properties whose column the row lacks keep their default or stay uninitialized.
     *
     * @template T of object
     *
     * @param class-string<T>         $class
     * @param array<array-key, mixed> $bindings
     *
     * @return list<T>
     *
     * @throws EntityMappingException When the class is not a valid entity or a row cannot be hydrated
     * @throws MysqlQueryException    When the statement fails
     * @throws Throwable              When acquiring the database fails
     */
    public function query(string $class, string $sql, array $bindings = []): array
    {
        $metadata = $this->metadata->get($class);
        $entities = [];

        foreach ($this->mysql->get($metadata->connection)->select($sql, $bindings) as $row) {
            /** @var T $entity */
            $entity = EntityValues::hydrate($metadata, $row);
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * Insert the entity's row. When its generated id is null or not initialized, MySQL generates it with
     * AUTO_INCREMENT and the entity receives it.
     *
     * @throws EntityMappingException When the class is not a valid entity, a property is not initialized, or MySQL
     *                                generated no AUTO_INCREMENT value for a generated id, after the row is inserted
     * @throws Throwable              When acquiring the database or running the statement fails
     */
    public function insert(object $entity): void
    {
        $metadata = $this->metadata->get($entity::class);
        $generate = $metadata->generated && null === EntityValues::identifier($metadata, $entity);
        [$sql, $bindings] = EntitySql::insert($metadata, EntityValues::extract($metadata, $entity, !$generate));
        $database = $this->mysql->get($metadata->connection);
        $database->execute($sql, $bindings);

        if ($generate) {
            $id = $database->lastInsertId();

            if ('0' === $id) {
                throw new EntityMappingException(sprintf(
                    'MySQL generated no AUTO_INCREMENT value for the %s row; an id without AUTO_INCREMENT needs'
                    . ' #[Id(generated: false)] and a value before insert().',
                    $entity::class,
                ));
            }

            $metadata->id->property->setValue($entity, ColumnValues::toProperty($metadata->id, $id));
        }
    }

    /**
     * Update every column of the entity's row, found by its id.
     *
     * @throws EntityMappingException When the class is not a valid entity, the entity has no id, or a property is not
     *                                initialized
     * @throws Throwable              When acquiring the database or running the statement fails
     */
    public function update(object $entity): void
    {
        $metadata = $this->metadata->get($entity::class);
        $id = EntityValues::identifier($metadata, $entity) ?? throw new EntityMappingException(sprintf(
            'The %s to update has no id.',
            $entity::class,
        ));
        $values = EntityValues::extract($metadata, $entity, false);

        if ([] !== $values) {
            [$sql, $bindings] = EntitySql::update($metadata, $values, $id);
            $this->mysql->get($metadata->connection)->execute($sql, $bindings);
        }
    }

    /**
     * Insert the entity when its generated id is null or not initialized, and update its row otherwise.
     *
     * @throws EntityMappingException When the class is not a valid entity, its id is not generated, or a property is
     *                                not initialized
     * @throws Throwable              When acquiring the database or running the statement fails
     */
    public function save(object $entity): void
    {
        $metadata = $this->metadata->get($entity::class);

        if (!$metadata->generated) {
            throw new EntityMappingException(sprintf(
                '%s has an id that MySQL does not generate; use insert() or update() for it.',
                $entity::class,
            ));
        }

        if (null === EntityValues::identifier($metadata, $entity)) {
            $this->insert($entity);
        } else {
            $this->update($entity);
        }
    }

    /**
     * Delete the entity's row, found by its id.
     *
     * @throws EntityMappingException When the class is not a valid entity or the entity has no id
     * @throws Throwable              When acquiring the database or running the statement fails
     */
    public function delete(object $entity): void
    {
        $metadata = $this->metadata->get($entity::class);
        $id = EntityValues::identifier($metadata, $entity) ?? throw new EntityMappingException(sprintf(
            'The %s to delete has no id.',
            $entity::class,
        ));
        [$sql, $bindings] = EntitySql::delete($metadata, $id);
        $this->mysql->get($metadata->connection)->execute($sql, $bindings);
    }
}
