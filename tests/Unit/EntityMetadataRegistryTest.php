<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use SuperKernel\Mysql\Attribute\Table;
use SuperKernel\Mysql\Constants\ColumnType;
use SuperKernel\Mysql\Exception\EntityMappingException;
use SuperKernel\Mysql\Mapping\EntityMetadataRegistry;
use SuperKernel\Mysql\Tests\Fixture\Entity\ArchivedNote;
use SuperKernel\Mysql\Tests\Fixture\Entity\Member;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Mysql\Tests\Fixture\Entity\Setting;
use SuperKernel\Mysql\Tests\Fixture\Mapping\AbstractEntity;
use SuperKernel\Mysql\Tests\Fixture\Mapping\DuplicateColumn;
use SuperKernel\Mysql\Tests\Fixture\Mapping\EmptyTableName;
use SuperKernel\Mysql\Tests\Fixture\Mapping\EntityWithoutId;
use SuperKernel\Mysql\Tests\Fixture\Mapping\EntityWithTwoIds;
use SuperKernel\Mysql\Tests\Fixture\Mapping\GeneratedFloatId;
use SuperKernel\Mysql\Tests\Fixture\Mapping\GeneratedIdWithDefault;
use SuperKernel\Mysql\Tests\Fixture\Mapping\IdWithoutColumn;
use SuperKernel\Mysql\Tests\Fixture\Mapping\InterfaceTypedDate;
use SuperKernel\Mysql\Tests\Fixture\Mapping\NotAnEntity;
use SuperKernel\Mysql\Tests\Fixture\Mapping\StaticColumn;
use SuperKernel\Mysql\Tests\Fixture\Mapping\UnionColumnType;
use SuperKernel\Mysql\Tests\Fixture\Mapping\UnsupportedColumnType;
use SuperKernel\Reflector\Reflector;

use function array_keys;
use function array_map;

final class EntityMetadataRegistryTest extends TestCase
{
    public function testReadsTheTableColumnsAndIdOfAnEntity(): void
    {
        $registry = new EntityMetadataRegistry(new Reflector());
        $metadata = $registry->get(Member::class);

        self::assertSame($metadata, $registry->get(Member::class), 'A class is read once.');
        self::assertSame(Member::class, $metadata->class->getName());
        self::assertSame('members', $metadata->table);
        self::assertNull($metadata->connection);
        self::assertTrue($metadata->generated);
        self::assertSame($metadata->columns['id'], $metadata->id);
        self::assertSame([
            'id',
            'name',
            'points',
            'admin',
            'joinedAt',
            'status',
            'level',
            'tags',
        ], array_keys($metadata->columns));
        self::assertSame([
            'id'       => 'id',
            'name'     => 'name',
            'points'   => 'score',
            'admin'    => 'admin',
            'joinedAt' => 'joined_at',
            'status'   => 'status',
            'level'    => 'level',
            'tags'     => 'tags',
        ], array_map(static fn($column): string => $column->column, $metadata->columns));
        self::assertSame([
            'id'       => ColumnType::Integer,
            'name'     => ColumnType::String,
            'points'   => ColumnType::Float,
            'admin'    => ColumnType::Boolean,
            'joinedAt' => ColumnType::DateTime,
            'status'   => ColumnType::Enum,
            'level'    => ColumnType::Enum,
            'tags'     => ColumnType::Json,
        ], array_map(static fn($column): ColumnType => $column->type, $metadata->columns));
        self::assertTrue($metadata->column('points')->nullable);
        self::assertFalse($metadata->column('name')->nullable);
        self::assertSame(MemberStatus::class, $metadata->column('status')->enum);
        self::assertFalse($metadata->column('status')->integerEnum);
        self::assertSame(MemberLevel::class, $metadata->column('level')->enum);
        self::assertTrue($metadata->column('level')->integerEnum);
    }

    public function testReadsTheConfigurationItemAndAnIdThatMysqlDoesNotGenerate(): void
    {
        $registry = new EntityMetadataRegistry(new Reflector());
        $note = $registry->get(ArchivedNote::class);
        $setting = $registry->get(Setting::class);

        self::assertSame('archive', $note->connection);
        self::assertTrue($note->generated);
        self::assertFalse($setting->generated);
        self::assertSame('setting_key', $setting->id->column);
        self::assertSame(ColumnType::String, $setting->id->type);
    }

    public function testMapsADateTimeInterfaceProperty(): void
    {
        $column = new EntityMetadataRegistry(new Reflector())->get(InterfaceTypedDate::class)->column('happenedAt');

        self::assertSame(ColumnType::DateTime, $column->type);
        self::assertSame('happened_at', $column->column);
    }

    public function testAnUnmappedPropertyIsNotAColumn(): void
    {
        $metadata = new EntityMetadataRegistry(new Reflector())->get(Member::class);

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(Member::class . ' maps no column to a property named unmapped.');

        $metadata->column('unmapped');
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function invalidMappings(): iterable
    {
        yield 'no table' => [
            NotAnEntity::class,
            NotAnEntity::class . ' is not an entity: it declares no ' . Table::class . '.',
        ];
        yield 'abstract class' => [
            AbstractEntity::class,
            AbstractEntity::class . ' must be a concrete class to be an entity.',
        ];
        yield 'no id' => [
            EntityWithoutId::class,
            EntityWithoutId::class . ' marks no column as its id.',
        ];
        yield 'two ids' => [
            EntityWithTwoIds::class,
            EntityWithTwoIds::class . ' marks more than one id.',
        ];
        yield 'id without a column' => [
            IdWithoutColumn::class,
            IdWithoutColumn::class . '::$id marks an id without a column.',
        ];
        yield 'unsupported type' => [
            UnsupportedColumnType::class,
            UnsupportedColumnType::class . '::$changedAt has the type DateTime, which a column cannot hold; use int,'
            . ' float, string, bool, array, DateTimeImmutable, or a backed enum.',
        ];
        yield 'union type' => [
            UnionColumnType::class,
            UnionColumnType::class . '::$reference needs one declared type to be a column.',
        ];
        yield 'static property' => [
            StaticColumn::class,
            StaticColumn::class . '::$shared is static and cannot be a column.',
        ];
        yield 'duplicate column' => [
            DuplicateColumn::class,
            DuplicateColumn::class . ' maps the column name twice.',
        ];
        yield 'generated float id' => [
            GeneratedFloatId::class,
            GeneratedFloatId::class . '::$id is a generated id, which must be an int or a string.',
        ];
        yield 'invalid attribute argument' => [
            EmptyTableName::class,
            EmptyTableName::class . ' declares a mapping attribute with an invalid argument: Table name must be'
            . ' non-empty and contain no NUL bytes.',
        ];
        yield 'generated id with a default' => [
            GeneratedIdWithDefault::class,
            GeneratedIdWithDefault::class . '::$id is a generated id, which must default to null or have no default.',
        ];
    }

    /** @param class-string $class */
    #[DataProvider('invalidMappings')]
    public function testRejectsAnInvalidMapping(string $class, string $message): void
    {
        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs($message);

        new EntityMetadataRegistry(new Reflector())->get($class);
    }

    public function testRejectsAClassThatDoesNotExist(): void
    {
        $class = 'SuperKernel\Mysql\Tests\Fixture\Mapping\Missing';

        try {
            new EntityMetadataRegistry(new Reflector())->get($class);
            self::fail('A class that does not exist is not an entity.');
        } catch (EntityMappingException $exception) {
            self::assertSame(
                $class . ' is not an entity: Class "' . $class . '" does not exist',
                $exception->getMessage(),
            );
            self::assertInstanceOf(ReflectionException::class, $exception->getPrevious());
        }
    }
}
