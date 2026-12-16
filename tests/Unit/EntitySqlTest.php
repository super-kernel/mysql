<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Exception\EntityMappingException;
use SuperKernel\Mysql\Mapping\EntityMetadata;
use SuperKernel\Mysql\Mapping\EntityMetadataRegistry;
use SuperKernel\Mysql\Mapping\EntitySql;
use SuperKernel\Mysql\Mapping\Identifier;
use SuperKernel\Mysql\Tests\Fixture\Entity\Member;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Mysql\Tests\Fixture\Entity\Setting;
use SuperKernel\Reflector\Reflector;
use Throwable;

final class EntitySqlTest extends TestCase
{
    private const string COLUMNS = '`id`, `name`, `score`, `admin`, `joined_at`, `status`, `level`, `tags`';

    public function testSelectsEveryMappedColumn(): void
    {
        self::assertSame([
            'SELECT ' . self::COLUMNS . ' FROM `members`',
            [],
        ], EntitySql::select($this->member(), [], [], null, null));
    }

    public function testMatchesEqualityNullAndLists(): void
    {
        self::assertSame([
            'SELECT ' . self::COLUMNS . ' FROM `members` WHERE `status` = ? AND `score` IS NULL AND `id` IN (?, ?)',
            [
                MemberStatus::Blocked,
                1,
                2,
            ],
        ], EntitySql::select($this->member(), [
            'status' => MemberStatus::Blocked,
            'points' => null,
            'id'     => [
                1,
                2,
            ],
        ], [], null, null));
    }

    public function testAnEmptyListMatchesNothing(): void
    {
        self::assertSame([
            'SELECT ' . self::COLUMNS . ' FROM `members` WHERE FALSE',
            [],
        ], EntitySql::select($this->member(), [
            'id' => [],
        ], [], null, null));
    }

    public function testANullInAListMatchesNull(): void
    {
        self::assertSame([
            'SELECT ' . self::COLUMNS . ' FROM `members` WHERE (`score` IN (?) OR `score` IS NULL) AND `id` IS NULL',
            [
                1.5,
            ],
        ], EntitySql::select($this->member(), [
            'points' => [
                1.5,
                null,
            ],
            'id' => [
                null,
            ],
        ], [], null, null));
    }

    public function testBindsEachCriterionAsItsColumnCompares(): void
    {
        self::assertSame([
            'SELECT COUNT(*) FROM `members` WHERE `id` = ? AND `name` = ? AND `status` IN (?, ?)',
            [
                5,
                '0',
                MemberStatus::Blocked,
                MemberStatus::Active,
            ],
        ], EntitySql::count($this->member(), [
            'id'     => '5',
            'name'   => 0,
            'status' => [
                'blocked',
                MemberStatus::Active,
            ],
        ]));
    }

    public function testOrdersLimitsAndSkipsRows(): void
    {
        self::assertSame([
            'SELECT ' . self::COLUMNS . ' FROM `members` WHERE `admin` = ?'
            . ' ORDER BY `name` DESC, `joined_at` ASC LIMIT ? OFFSET ?',
            [
                false,
                10,
                20,
            ],
        ], EntitySql::select($this->member(), [
            'admin' => false,
        ], [
            'name'     => 'desc',
            'joinedAt' => 'ASC',
        ], 10, 20));
    }

    /** @return iterable<string, array{Closure(EntityMetadata): mixed, class-string, string}> */
    public static function invalidQueries(): iterable
    {
        yield 'unknown direction' => [
            static fn(EntityMetadata $metadata): array => EntitySql::select($metadata, [], [
                'name' => 'sideways',
            ], null, null),
            InvalidArgumentException::class,
            'An order direction must be ASC or DESC.',
        ];
        yield 'negative limit' => [
            static fn(EntityMetadata $metadata): array => EntitySql::select($metadata, [], [], -1, null),
            InvalidArgumentException::class,
            'A limit must not be negative.',
        ];
        yield 'offset without a limit' => [
            static fn(EntityMetadata $metadata): array => EntitySql::select($metadata, [], [], null, 5),
            InvalidArgumentException::class,
            'An offset needs a limit and must not be negative.',
        ];
        yield 'negative offset' => [
            static fn(EntityMetadata $metadata): array => EntitySql::select($metadata, [], [], 5, -1),
            InvalidArgumentException::class,
            'An offset needs a limit and must not be negative.',
        ];
        yield 'list criterion with keys' => [
            static fn(EntityMetadata $metadata): array => EntitySql::count($metadata, [
                'id' => [
                    'first' => 1,
                ],
            ]),
            InvalidArgumentException::class,
            'The IN criterion for id must be a list.',
        ];
        yield 'text for an integer criterion' => [
            static fn(EntityMetadata $metadata): array => EntitySql::count($metadata, [
                'id' => '1abc',
            ]),
            InvalidArgumentException::class,
            'The criterion for ' . Member::class . '::$id must be an int or its digits; string was given.',
        ];
        yield 'JSON criterion' => [
            static fn(EntityMetadata $metadata): array => EntitySql::count($metadata, [
                'tags' => 'core',
            ]),
            EntityMappingException::class,
            'The JSON column tags cannot be a criterion; select it with SQL instead.',
        ];
        yield 'unmapped criterion' => [
            static fn(EntityMetadata $metadata): array => EntitySql::count($metadata, [
                'email' => 'ada@example.com',
            ]),
            EntityMappingException::class,
            Member::class . ' maps no column to a property named email.',
        ];
        yield 'unmapped order' => [
            static fn(EntityMetadata $metadata): array => EntitySql::select($metadata, [], [
                'email' => 'ASC',
            ], null, null),
            EntityMappingException::class,
            Member::class . ' maps no column to a property named email.',
        ];
    }

    /**
     * @param Closure(EntityMetadata): mixed $query
     * @param class-string<Throwable>        $exception
     */
    #[DataProvider('invalidQueries')]
    public function testRejectsAnInvalidQuery(Closure $query, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessageIs($message);

        $query($this->member());
    }

    public function testCountsMatchingRows(): void
    {
        self::assertSame([
            'SELECT COUNT(*) FROM `members` WHERE `admin` = ?',
            [
                true,
            ],
        ], EntitySql::count($this->member(), [
            'admin' => true,
        ]));
    }

    public function testInsertsTheGivenColumns(): void
    {
        self::assertSame([
            'INSERT INTO `members` (`name`, `admin`) VALUES (?, ?)',
            [
                'Ada',
                true,
            ],
        ], EntitySql::insert($this->member(), [
            'name'  => 'Ada',
            'admin' => true,
        ]));
    }

    public function testInsertsOnlyDefaultsWithoutColumns(): void
    {
        self::assertSame([
            'INSERT INTO `members` () VALUES ()',
            [],
        ], EntitySql::insert($this->member(), []));
    }

    public function testUpdatesAndDeletesTheRowOfAnId(): void
    {
        $setting = new EntityMetadataRegistry(new Reflector())->get(Setting::class);

        self::assertSame([
            'UPDATE `settings` SET `value` = ? WHERE `setting_key` = ?',
            [
                'dark',
                'theme',
            ],
        ], EntitySql::update($setting, [
            'value' => 'dark',
        ], 'theme'));
        self::assertSame([
            'DELETE FROM `settings` WHERE `setting_key` = ?',
            [
                'theme',
            ],
        ], EntitySql::delete($setting, 'theme'));
    }

    public function testQuotesIdentifiersWithBackticks(): void
    {
        self::assertSame('`members`', Identifier::quote('members'));
        self::assertSame('`odd``name`', Identifier::quote('odd`name'));
    }

    private function member(): EntityMetadata
    {
        return new EntityMetadataRegistry(new Reflector())->get(Member::class);
    }
}
