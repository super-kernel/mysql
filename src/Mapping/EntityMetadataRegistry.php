<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use SuperKernel\Contract\ReflectorInterface;
use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;
use SuperKernel\Mysql\Constants\ColumnType;
use SuperKernel\Mysql\Exception\EntityMappingException;

use function is_subclass_of;
use function sprintf;

/**
 * Reads the mapping of an entity class from its attributes once, when the class is first used.
 *
 * @internal
 */
final class EntityMetadataRegistry
{
    /** @var array<class-string, EntityMetadata> */
    private array $metadata = [];

    public function __construct(private readonly ReflectorInterface $reflector)
    {
    }

    /**
     * @param class-string $class
     *
     * @throws EntityMappingException When the class is not an entity or its mapping is invalid
     */
    public function get(string $class): EntityMetadata
    {
        if (isset($this->metadata[$class])) {
            return $this->metadata[$class];
        }

        try {
            $metadata = $this->read($class);
        } catch (ReflectionException $exception) {
            throw new EntityMappingException(sprintf(
                '%s is not an entity: %s',
                $class,
                $exception->getMessage(),
            ), 0, $exception);
        } catch (InvalidArgumentException $exception) {
            // The mapping attributes check their arguments when they are created.
            throw new EntityMappingException(sprintf(
                '%s declares a mapping attribute with an invalid argument: %s',
                $class,
                $exception->getMessage(),
            ), 0, $exception);
        }

        return $this->metadata[$class] = $metadata;
    }

    /**
     * @param class-string $class
     *
     * @throws EntityMappingException When the class is not an entity or its mapping is invalid
     * @throws ReflectionException    When the class does not exist
     */
    private function read(string $class): EntityMetadata
    {
        $reflection = $this->reflector->reflectClass($class);
        /** @var list<ReflectionAttribute<Table>> $tables */
        $tables = $reflection->getAttributes(Table::class);

        if ([] === $tables) {
            throw new EntityMappingException(sprintf('%s is not an entity: it declares no %s.', $class, Table::class));
        }

        if ($reflection->isAbstract() || $reflection->isInterface() || $reflection->isEnum()) {
            throw new EntityMappingException(sprintf('%s must be a concrete class to be an entity.', $class));
        }

        $table = $tables[0]->newInstance();
        $columns = [];
        $names = [];
        $id = null;
        $generated = false;

        foreach ($reflection->getProperties() as $property) {
            /** @var list<ReflectionAttribute<Column>> $columnAttributes */
            $columnAttributes = $property->getAttributes(Column::class);
            /** @var list<ReflectionAttribute<Id>> $idAttributes */
            $idAttributes = $property->getAttributes(Id::class);
            $location = $class . '::$' . $property->getName();

            if ([] === $columnAttributes) {
                if ([] !== $idAttributes) {
                    throw new EntityMappingException(sprintf('%s marks an id without a column.', $location));
                }

                continue;
            }

            $column = $this->column($property, $columnAttributes[0]->newInstance(), $location);

            if (isset($names[$column->column])) {
                throw new EntityMappingException(sprintf('%s maps the column %s twice.', $class, $column->column));
            }

            $names[$column->column] = true;

            if ([] !== $idAttributes) {
                if (null !== $id) {
                    throw new EntityMappingException(sprintf('%s marks more than one id.', $class));
                }

                $id = $column;
                $generated = $idAttributes[0]->newInstance()->generated;

                if ($generated && ColumnType::Integer !== $column->type && ColumnType::String !== $column->type) {
                    throw new EntityMappingException(sprintf(
                        '%s is a generated id, which must be an int or a string.',
                        $location,
                    ));
                }

                // save() inserts an entity whose generated id is null or not initialized, and updates any other.
                if ($generated && $property->hasDefaultValue() && null !== $property->getDefaultValue()) {
                    throw new EntityMappingException(sprintf(
                        '%s is a generated id, which must default to null or have no default.',
                        $location,
                    ));
                }
            }

            $columns[$property->getName()] = $column;
        }

        if (null === $id) {
            throw new EntityMappingException(sprintf('%s marks no column as its id.', $class));
        }

        return new EntityMetadata($reflection, $table->name, $table->connection, $id, $generated, $columns);
    }

    /**
     * An enum type reaches reflectEnum() only as a backed enum that exists, so reflecting it cannot fail.
     *
     * @throws EntityMappingException When the property cannot be a column
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    private function column(ReflectionProperty $property, Column $attribute, string $location): ColumnMetadata
    {
        if ($property->isStatic()) {
            throw new EntityMappingException(sprintf('%s is static and cannot be a column.', $location));
        }

        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType) {
            throw new EntityMappingException(sprintf('%s needs one declared type to be a column.', $location));
        }

        $name = $type->getName();
        $columnType = match ($name) {
            'int'                                              => ColumnType::Integer,
            'float'                                            => ColumnType::Float,
            'string'                                           => ColumnType::String,
            'bool'                                             => ColumnType::Boolean,
            'array'                                            => ColumnType::Json,
            DateTimeImmutable::class, DateTimeInterface::class => ColumnType::DateTime,
            default                                            => is_subclass_of($name, BackedEnum::class)
                ? ColumnType::Enum
                : throw new EntityMappingException(sprintf(
                    '%s has the type %s, which a column cannot hold; use int, float, string, bool, array,'
                    . ' DateTimeImmutable, or a backed enum.',
                    $location,
                    $name,
                )),
        };
        $enum = null;
        $integerEnum = false;

        if (ColumnType::Enum === $columnType) {
            /** @var class-string<BackedEnum> $name */
            $enum = $name;
            $integerEnum = 'int' === $this->reflector->reflectEnum($name)->getBackingType()?->getName();
        }

        return new ColumnMetadata(
            $property,
            $attribute->name ?? $property->getName(),
            $columnType,
            $type->allowsNull(),
            $enum,
            $integerEnum,
        );
    }
}
