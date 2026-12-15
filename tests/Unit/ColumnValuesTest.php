<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use DateMalformedStringException;
use DateTimeImmutable;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Exception\EntityMappingException;
use SuperKernel\Mysql\Mapping\ColumnMetadata;
use SuperKernel\Mysql\Mapping\ColumnValues;
use SuperKernel\Mysql\Mapping\EntityMetadataRegistry;
use SuperKernel\Mysql\Tests\Fixture\Entity\Member;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Reflector\Reflector;
use ValueError;

final class ColumnValuesTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, mixed}> */
    public static function convertibleValues(): iterable
    {
        yield 'int' => [
            'id',
            5,
            5,
        ];
        yield 'integer text' => [
            'id',
            '42',
            42,
        ];
        yield 'float' => [
            'points',
            9.5,
            9.5,
        ];
        yield 'int as float' => [
            'points',
            3,
            3.0,
        ];
        yield 'DECIMAL text as float' => [
            'points',
            '12.50',
            12.5,
        ];
        yield 'null for a nullable property' => [
            'points',
            null,
            null,
        ];
        yield 'string' => [
            'name',
            'Ada',
            'Ada',
        ];
        yield 'int as string' => [
            'name',
            42,
            '42',
        ];
        yield 'float as its exact decimal' => [
            'name',
            0.1 + 0.2,
            '0.30000000000000004',
        ];
        yield 'one as true' => [
            'admin',
            1,
            true,
        ];
        yield 'zero as false' => [
            'admin',
            0,
            false,
        ];
        yield 'one text as true' => [
            'admin',
            '1',
            true,
        ];
        yield 'zero text as false' => [
            'admin',
            '0',
            false,
        ];
        yield 'string-backed enum' => [
            'status',
            'blocked',
            MemberStatus::Blocked,
        ];
        yield 'int-backed enum' => [
            'level',
            2,
            MemberLevel::Premium,
        ];
        yield 'int-backed enum from integer text' => [
            'level',
            '1',
            MemberLevel::Basic,
        ];
        yield 'JSON object' => [
            'tags',
            '{"team": "core", "rank": 1}',
            [
                'team' => 'core',
                'rank' => 1,
            ],
        ];
        yield 'JSON array' => [
            'tags',
            '[1, 2]',
            [
                1,
                2,
            ],
        ];
    }

    #[DataProvider('convertibleValues')]
    public function testConvertsAColumnValueForItsProperty(string $property, mixed $value, mixed $expected): void
    {
        self::assertSame($expected, ColumnValues::toProperty($this->column($property), $value));
    }

    public function testReadsDateAndTimeTextAsAnImmutableDate(): void
    {
        $value = ColumnValues::toProperty($this->column('joinedAt'), '2026-12-01 10:00:00.250000');

        self::assertInstanceOf(DateTimeImmutable::class, $value);
        self::assertSame('2026-12-01 10:00:00.250000', $value->format('Y-m-d H:i:s.u'));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function unconvertibleValues(): iterable
    {
        yield 'padded integer text' => [
            'id',
            '007',
        ];
        yield 'float for an int' => [
            'id',
            4.0,
        ];
        yield 'text for a float' => [
            'points',
            'many',
        ];
        yield 'null for a non-nullable property' => [
            'name',
            null,
        ];
        yield 'bool for a string' => [
            'name',
            true,
        ];
        yield 'two for a bool' => [
            'admin',
            2,
        ];
        yield 'number for a date' => [
            'joinedAt',
            20261201,
        ];
        yield 'fraction for an int-backed enum' => [
            'level',
            '2.5',
        ];
        yield 'float for an int-backed enum' => [
            'level',
            1.0,
        ];
        yield 'JSON text that is no array' => [
            'tags',
            '"core"',
        ];
        yield 'decoded value for JSON' => [
            'tags',
            5,
        ];
    }

    #[DataProvider('unconvertibleValues')]
    public function testRejectsAValueThatThePropertyCannotTake(string $property, mixed $value): void
    {
        $column = $this->column($property);

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(
            'The value of column ' . $column->column . ' cannot be assigned to ' . Member::class . '::$' . $property
            . '.',
        );

        ColumnValues::toProperty($column, $value);
    }

    /** @return iterable<string, array{string, mixed, class-string}> */
    public static function failingConversions(): iterable
    {
        yield 'malformed date' => [
            'joinedAt',
            'yesterday-ish',
            DateMalformedStringException::class,
        ];
        yield 'unknown enum value' => [
            'status',
            'archived',
            ValueError::class,
        ];
        yield 'malformed JSON' => [
            'tags',
            '{"team":',
            JsonException::class,
        ];
    }

    /** @param class-string $cause */
    #[DataProvider('failingConversions')]
    public function testKeepsTheCauseOfAFailedConversion(string $property, mixed $value, string $cause): void
    {
        try {
            ColumnValues::toProperty($this->column($property), $value);
            self::fail('The conversion must fail.');
        } catch (EntityMappingException $exception) {
            self::assertInstanceOf($cause, $exception->getPrevious());
        }
    }

    public function testEncodesAnArrayForAJsonColumn(): void
    {
        self::assertSame(
            '{"path":"/srv/app","name":"名前","ratio":1.0}',
            ColumnValues::toDatabase($this->column('tags'), [
                'path'  => '/srv/app',
                'name'  => '名前',
                'ratio' => 1.0,
            ]),
        );
    }

    public function testPassesOtherValuesOnUnchanged(): void
    {
        $date = new DateTimeImmutable('2026-12-01 10:00:00');

        self::assertSame($date, ColumnValues::toDatabase($this->column('joinedAt'), $date));
        self::assertSame(MemberStatus::Active, ColumnValues::toDatabase($this->column('status'), MemberStatus::Active));
        self::assertNull(ColumnValues::toDatabase($this->column('tags'), null));
    }

    public function testRejectsAnArrayThatJsonCannotEncode(): void
    {
        try {
            ColumnValues::toDatabase($this->column('tags'), [
                'name' => "\xB1",
            ]);
            self::fail('Invalid UTF-8 must not be encoded.');
        } catch (EntityMappingException $exception) {
            self::assertSame(
                'The value of ' . Member::class . '::$tags cannot be encoded as JSON for column tags.',
                $exception->getMessage(),
            );
            self::assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    private function column(string $property): ColumnMetadata
    {
        return new EntityMetadataRegistry(new Reflector())->get(Member::class)->column($property);
    }
}
