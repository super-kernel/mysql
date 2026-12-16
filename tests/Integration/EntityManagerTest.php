<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\EntityManager;
use SuperKernel\Mysql\Exception\EntityMappingException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Mysql\Tests\Fixture\Entity\ArchivedNote;
use SuperKernel\Mysql\Tests\Fixture\Entity\Member;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Mysql\Tests\Fixture\Entity\Setting;
use SuperKernel\Mysql\Tests\Fixture\Entity\Token;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use SuperKernel\Reflector\Reflector;
use Throwable;

use function array_map;

final class EntityManagerTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testStoresFindsChangesAndRemovesEntities(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::member('Ada');
            $ada->admin = true;
            $ada->tags = [
                'team' => 'core',
            ];
            $entities->save($ada);
            $grace = self::member('Grace');
            $grace->level = MemberLevel::Premium;
            $entities->insert($grace);
            $linus = self::member('Linus');
            $linus->points = 0.1 + 0.2;
            $entities->save($linus);

            self::assertSame([
                1,
                2,
                3,
            ], [
                $ada->id,
                $grace->id,
                $linus->id,
            ]);

            $found = $entities->find(Member::class, 1);
            self::assertInstanceOf(Member::class, $found);
            self::assertNotSame($ada, $found);
            self::assertSame('Ada', $found->name);
            self::assertTrue($found->admin);
            self::assertNull($found->points);
            self::assertSame('2026-12-01 10:00:00.250000', $found->joinedAt->format('Y-m-d H:i:s.u'));
            self::assertSame(MemberStatus::Active, $found->status);
            self::assertSame(MemberLevel::Basic, $found->level);
            self::assertSame([
                'team' => 'core',
            ], $found->tags);

            $found->points = 9.5;
            $found->status = MemberStatus::Blocked;
            $entities->save($found);

            self::assertSame(9.5, $entities->find(Member::class, 1)?->points);
            self::assertSame(1, $entities->count(Member::class, [
                'status' => MemberStatus::Blocked,
            ]));
            self::assertSame(MemberLevel::Premium, $entities->findOneBy(Member::class, [
                'name' => 'Grace',
            ])?->level);
            self::assertSame(0.30000000000000004, $entities->findOneBy(Member::class, [
                'name' => 'Linus',
            ])?->points);
            self::assertSame([
                'Linus',
                'Grace',
            ], self::names($entities->findBy(Member::class, [
                'id' => [
                    2,
                    3,
                ],
            ], [
                'name' => 'DESC',
            ])));
            self::assertSame([
                'Grace',
            ], self::names($entities->findBy(Member::class, [], [
                'id' => 'ASC',
            ], 1, 1)));

            $entities->delete($grace);

            self::assertNull($entities->find(Member::class, 2));
            self::assertSame(2, $entities->count(Member::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testHydratesTheRowsOfSql(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $entities->insert(self::member('Ada'));

            $members = $entities->query(Member::class, 'SELECT id, name FROM members WHERE name = ?', [
                'Ada',
            ]);

            self::assertCount(1, $members);
            self::assertSame('Ada', $members[0]->name);
            self::assertFalse(new ReflectionProperty(Member::class, 'joinedAt')->isInitialized($members[0]));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testEntityWritesTakePartInTheCoroutineTransaction(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $cause = new RuntimeException('roll back');

            try {
                $mysql->get()->transaction(static function () use ($entities, $cause): never {
                    $entities->insert(self::member('Rolled back'));

                    throw $cause;
                });
                self::fail('transaction() must rethrow the failure of its callback.');
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertSame(0, $entities->count(Member::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnEntityReadWithoutAllItsColumnsIsNotUpdated(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::member('Ada');
            $ada->admin = true;
            $entities->insert($ada);
            [$partial] = $entities->query(Member::class, 'SELECT id, name FROM members WHERE id = ?', [
                $ada->id,
            ]);
            self::assertInstanceOf(Member::class, $partial);
            $partial->name = 'Ada Lovelace';

            try {
                $entities->save($partial);
                self::fail('Saving an entity read without all its columns must fail.');
            } catch (EntityMappingException $exception) {
                self::assertSame(
                    'The ' . Member::class . ' was read without all of its columns, so updating it would overwrite the'
                    . ' ones it lacks; read it with find() or findBy() first.',
                    $exception->getMessage(),
                );
            }

            self::assertTrue($entities->find(Member::class, $ada->id)?->admin);

            $entities->delete($partial);

            self::assertSame(0, $entities->count(Member::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testCriteriaMatchOnlyWhatTheirColumnsHold(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $entities->insert(self::member('Ada'));

            // MySQL would compare the names as numbers with 0 and match every name that starts with a letter.
            self::assertNull($entities->findOneBy(Member::class, [
                'name' => 0,
            ]));

            try {
                $entities->find(Member::class, '1abc');
                self::fail('An id that MySQL would convert must be refused.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(
                    'The criterion for ' . Member::class . '::$id must be an int or its digits; string was given.',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testANullInAListMatchesRowsWithoutAValue(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::member('Ada');
            $ada->points = 9.5;
            $entities->insert($ada);
            $entities->insert(self::member('Grace'));
            $linus = self::member('Linus');
            $linus->points = 1.5;
            $entities->insert($linus);

            self::assertSame([
                'Ada',
                'Grace',
            ], self::names($entities->findBy(Member::class, [
                'points' => [
                    9.5,
                    null,
                ],
            ], [
                'id' => 'ASC',
            ])));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testExchangesDatesInTheTimeZoneOfTheItem(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $member = self::member('Ada');
            // 2025-12-01 10:00:00 UTC, which the item's zone writes as 18:00.
            $member->joinedAt = new DateTimeImmutable('@1764583200');
            $entities->insert($member);

            self::assertSame('2025-12-01 18:00:00.000000', $mysql->get()->scalar(
                'SELECT joined_at FROM members WHERE id = ?',
                [
                    $member->id,
                ],
            ));

            $found = $entities->find(Member::class, $member->id);

            self::assertInstanceOf(Member::class, $found);
            self::assertSame(1764583200, $found->joinedAt->getTimestamp());
            self::assertSame('+08:00', $found->joinedAt->getTimezone()->getName());
        }, MysqlServer::config(timezone: '+08:00'));
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testANamedItemServesTheEntitiesThatNameIt(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $note = new ArchivedNote();
            $note->text = 'kept';
            $default = $mysql->get();
            $default->beginTransaction();
            $entities->insert($note);
            $default->rollBack();

            self::assertNotNull($note->id);
            self::assertSame('kept', $entities->find(ArchivedNote::class, $note->id)?->text);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnIdThatMysqlDoesNotGenerateIsWrittenExplicitly(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $setting = new Setting();
            $setting->key = 'theme';
            $setting->value = 'light';
            $entities->insert($setting);
            $setting->value = 'dark';
            $entities->update($setting);

            self::assertSame('dark', $entities->find(Setting::class, 'theme')?->value);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAGeneratedIdThatAutoIncrementDoesNotFillIsReported(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $token = new Token();
            $token->label = 'api';

            try {
                $entities->insert($token);
                self::fail('A column default is no AUTO_INCREMENT value.');
            } catch (EntityMappingException $exception) {
                self::assertSame(
                    'MySQL generated no AUTO_INCREMENT value for the ' . Token::class . ' row; an id without'
                    . ' AUTO_INCREMENT needs #[Id(generated: false)] and a value before insert().',
                    $exception->getMessage(),
                );
            }
        });
    }

    private static function member(string $name): Member
    {
        $member = new Member();
        $member->name = $name;
        $member->joinedAt = new DateTimeImmutable('2026-12-01 10:00:00.250000');

        return $member;
    }

    /**
     * @param list<Member> $members
     *
     * @return list<string>
     */
    private static function names(array $members): array
    {
        return array_map(static fn(Member $member): string => $member->name, $members);
    }

    /**
     * Run the test in a coroutine against fresh tables, with the default item and an archive item.
     *
     * @param Closure(EntityManager, MysqlFactory): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withEntities(Closure $test, ?MysqlConfig $primary = null): void
    {
        $registry = new ConfigurationRegistry([
            'primary' => $primary ?? MysqlServer::config(),
            'archive' => MysqlServer::config(),
        ]);
        $pool = new MysqlPool();
        $mysql = new MysqlFactory($pool, new MysqlOptionLoader($registry));
        $entities = new EntityManager($mysql, new Reflector());

        $this->runCoroutine(static function () use ($test, $pool, $mysql, $entities): void {
            try {
                self::createTables($mysql->get());
                $test($entities, $mysql);
            } finally {
                $pool->close();
            }
        });
    }

    private static function createTables(Database $database): void
    {
        foreach ([
            'members' => 'id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL, score DOUBLE NULL,'
                . ' admin TINYINT(1) NOT NULL, joined_at DATETIME(6) NOT NULL, status VARCHAR(10) NOT NULL,'
                . ' level TINYINT NOT NULL, tags JSON NOT NULL',
            'archived_notes' => 'id INT AUTO_INCREMENT PRIMARY KEY, text VARCHAR(40) NOT NULL',
            'settings'       => 'setting_key VARCHAR(40) PRIMARY KEY, value VARCHAR(40) NOT NULL',
            'tokens'         => 'id CHAR(36) NOT NULL DEFAULT (UUID()) PRIMARY KEY, label VARCHAR(40) NOT NULL',
        ] as $table => $columns) {
            $database->execute('DROP TABLE IF EXISTS ' . $table);
            $database->execute('CREATE TABLE ' . $table . ' (' . $columns . ')');
        }
    }
}
