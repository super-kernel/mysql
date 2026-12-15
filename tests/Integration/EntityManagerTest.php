<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use DateTimeImmutable;
use ReflectionProperty;
use RuntimeException;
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
            try {
                $mysql->get()->transaction(static function () use ($entities): never {
                    $entities->insert(self::member('Rolled back'));

                    throw new RuntimeException('roll back');
                });
            } catch (RuntimeException) {
                // The transaction ended with the failure.
            }

            self::assertSame(0, $entities->count(Member::class));
        });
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
    private function withEntities(Closure $test): void
    {
        $registry = new ConfigurationRegistry([
            'primary' => MysqlServer::config(),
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
