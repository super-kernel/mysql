<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Query\Expression;
use SuperKernel\Mysql\Query\JoinClause;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Mysql\Tests\Fixture\RecordingPool;
use Throwable;

/** Covers the SQL and the bindings that the query builder writes, without a server. */
final class QueryBuilderTest extends TestCase
{
    public function testSelectsColumnsFromATable(): void
    {
        $database = self::database();

        self::assertQuery('SELECT * FROM `users`', [], $database->table('users'));
        self::assertQuery(
            'SELECT DISTINCT `u`.`id`, `name` AS `label`, `u`.*, COUNT(*) > ? FROM `app`.`users` AS `u`',
            [
                1,
            ],
            $database->table('app.users', 'u')->select('u.id', 'name AS label')->addSelect('u.*')
                ->selectRaw('COUNT(*) > ?', [
                    1,
                ])->distinct(),
        );
        self::assertQuery('SELECT `id` FROM `users` AS `u`', [], $database->table('users AS u')->select('id'));
        self::assertQuery('SELECT 1 + ?', [
            2,
        ], $database->query()->selectRaw('1 + ?', [
            2,
        ]));
        self::assertQuery(
            'SELECT `n` FROM (SELECT `id` AS `n` FROM `users`) AS `numbers`',
            [],
            $database->query()->fromSub($database->table('users')->select('id AS n'), 'numbers')->select('n'),
        );
    }

    public function testRefusesNamesThatAreNoNames(): void
    {
        $database = self::database();

        foreach ([
            'a function'         => static fn() => $database->table('users')->select('COUNT(*)'),
            'a quoted name'      => static fn() => $database->table('users')->select('`id`'),
            'three parts'        => static fn() => $database->table('a.b.c'),
            'a star as a table'  => static fn() => $database->table('users.*'),
            'two aliases'        => static fn() => $database->table('users AS u', 'v'),
            'a star with alias'  => static fn() => $database->table('users')->select('* AS all'),
            'a dotted alias'     => static fn() => $database->query()->fromSub($database->table('users'), 'a.b'),
            'an injected column' => static fn() => $database->table('users')->where('id = 1 OR 1', 1),
        ] as $case => $build) {
            try {
                $build();
                self::fail('The builder must refuse ' . $case . '.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringStartsWith('The query builder takes "', $exception->getMessage(), $case);
            }
        }
    }

    public function testWritesConditions(): void
    {
        $database = self::database();
        $query = $database->table('tickets')
            ->where('state', 'open')
            ->where('total', '>=', 10)
            ->orWhere('title', 'not  like', '%draft%')
            ->where(static fn(QueryBuilder $group): QueryBuilder => $group->where('a', 1)->orWhere('b', '<>', 2))
            ->whereNull('closed_at')
            ->orWhereNotNull('reopened_at')
            ->whereIn('id', [
                1,
                2,
            ])
            ->whereNotIn('owner', [
                'x',
            ])
            ->whereBetween('total', 1, 5)
            ->orWhereNotBetween('total', 7, 9)
            ->whereColumn('updated_at', '>', 'created_at')
            ->whereRaw('JSON_CONTAINS(tags, ?)', [
                '"a"',
            ])
            ->where(Expression::raw('LOWER(title)'), 'like', Expression::raw('LOWER(?)', [
                'T%',
            ]));

        self::assertQuery(
            'SELECT * FROM `tickets` WHERE `state` = ? AND `total` >= ? OR `title` NOT LIKE ? AND (`a` = ? OR `b` <> ?)'
            . ' AND `closed_at` IS NULL OR `reopened_at` IS NOT NULL AND `id` IN (?, ?) AND `owner` NOT IN (?)'
            . ' AND `total` BETWEEN ? AND ? OR `total` NOT BETWEEN ? AND ? AND `updated_at` > `created_at`'
            . ' AND JSON_CONTAINS(tags, ?) AND LOWER(title) LIKE LOWER(?)',
            [
                'open',
                10,
                '%draft%',
                1,
                2,
                1,
                2,
                'x',
                1,
                5,
                7,
                9,
                '"a"',
                'T%',
            ],
            $query,
        );
    }

    public function testWritesSubqueriesAndEmptyLists(): void
    {
        $database = self::database();
        $owners = $database->table('owners')->select('id')->where('active', true);

        self::assertQuery(
            'SELECT * FROM `tickets` WHERE `owner_id` IN (SELECT `id` FROM `owners` WHERE `active` = ?) AND FALSE'
            . ' OR TRUE AND EXISTS (SELECT * FROM `notes` WHERE `notes`.`ticket_id` = `tickets`.`id`)'
            . ' AND NOT EXISTS (SELECT * FROM `owners` WHERE `active` = ?)'
            . ' AND `total` > (SELECT AVG(total) FROM `tickets`)',
            [
                true,
                true,
            ],
            $database->table('tickets')
                ->whereIn('owner_id', $owners)
                ->whereIn('id', [])
                ->orWhereNotIn('id', [])
                ->whereExists($database->table('notes')->whereColumn('notes.ticket_id', '=', 'tickets.id'))
                ->whereNotExists($owners->select())
                ->where('total', '>', $database->table('tickets')->selectRaw('AVG(total)')),
        );
    }

    public function testRefusesConditionsThatMatchNothingSilently(): void
    {
        $database = self::database();

        foreach ([
            'a comparison with null' => [
                static fn() => $database->table('t')->where('a', null),
                'A MySQL comparison with null matches no row; use whereNull() or whereNotNull() instead.',
            ],
            'an operator and null' => [
                static fn() => $database->table('t')->where('a', '<>', null),
                'A MySQL comparison with null matches no row; use whereNull() or whereNotNull() instead.',
            ],
            'a list compared' => [
                static fn() => $database->table('t')->where('a', [
                    1,
                ]),
                'A MySQL comparison takes one value; use whereIn() for a list.',
            ],
            'null in a list' => [
                static fn() => $database->table('t')->whereIn('a', [
                    1,
                    null,
                ]),
                'A MySQL IN condition never matches null; add whereNull() or orWhereNull() for it.',
            ],
            'a map in IN' => [
                static fn() => $database->table('t')->whereIn('a', [
                    'k' => 1,
                ]),
                'The values of a MySQL IN condition must be a list.',
            ],
            'a null bound' => [
                static fn() => $database->table('t')->whereBetween('a', null, 1),
                'The bounds of a MySQL BETWEEN condition must not be null.',
            ],
            'an unknown operator' => [
                static fn() => $database->table('t')->where('a', 'REGEXP', 'x'),
                'A MySQL comparison operator must be one of =, <>, !=, <, <=, >, >=, <=>, LIKE, and NOT LIKE; "REGEXP"'
                . ' was given.',
            ],
            'an empty group' => [
                static fn() => $database->table('t')->where(static fn(QueryBuilder $query): QueryBuilder => $query),
                'A group of MySQL conditions must add at least one condition.',
            ],
            'a group without a query' => [
                static fn() => $database->table('t')->where(static fn(): null => null),
                'A condition callback must return the query that it built.',
            ],
            'named bindings' => [
                static fn() => $database->table('t')->whereRaw('a = :a', [
                    'a' => 1,
                ]),
                'The bindings of a MySQL expression must be a list for its ? placeholders.',
            ],
        ] as $case => [$build, $message]) {
            try {
                $build();
                self::fail('The builder must refuse ' . $case . '.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage(), $case);
            }
        }
    }

    public function testWritesJoins(): void
    {
        $database = self::database();
        $query = $database->table('users', 'u')
            ->select('u.id')
            ->join('orders AS o', 'o.user_id', '=', 'u.id')
            ->leftJoin('notes', static fn(JoinClause $join): JoinClause => $join
                ->on('notes.user_id', '=', 'u.id')
                ->orOn('notes.owner_id', '=', 'u.id')
                ->where('notes.state', 'open')
                ->orWhere('notes.total', '>', 3))
            ->rightJoin('teams', 'teams.id', '=', 'u.team_id')
            ->crossJoin('days')
            ->joinSub(
                $database->table('payments')->select('user_id')->where('paid', true),
                'p',
                'p.user_id',
                '=',
                'u.id',
            )
            ->leftJoinSub($database->table('tags'), 't', static fn(JoinClause $join): JoinClause => $join
                ->on('t.user_id', '=', 'u.id'))
            ->where('u.active', true);

        self::assertQuery(
            'SELECT `u`.`id` FROM `users` AS `u` INNER JOIN `orders` AS `o` ON `o`.`user_id` = `u`.`id`'
            . ' LEFT JOIN `notes` ON `notes`.`user_id` = `u`.`id` OR `notes`.`owner_id` = `u`.`id`'
            . ' AND `notes`.`state` = ? OR `notes`.`total` > ? RIGHT JOIN `teams` ON `teams`.`id` = `u`.`team_id`'
            . ' CROSS JOIN `days` INNER JOIN (SELECT `user_id` FROM `payments` WHERE `paid` = ?) AS `p`'
            . ' ON `p`.`user_id` = `u`.`id` LEFT JOIN (SELECT * FROM `tags`) AS `t` ON `t`.`user_id` = `u`.`id`'
            . ' WHERE `u`.`active` = ?',
            [
                'open',
                3,
                true,
                true,
            ],
            $query,
        );
    }

    public function testRefusesJoinsWithoutACondition(): void
    {
        $database = self::database();

        foreach ([
            'a column without operator' => static fn() => $database->table('a')->join('b', 'b.id'),
            'an empty callback'         => static fn() => $database->table('a')->join(
                'b',
                static fn(JoinClause $join): JoinClause => $join,
            ),
        ] as $case => $build) {
            try {
                $build();
                self::fail('The builder must refuse ' . $case . '.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringStartsWith('A ', $exception->getMessage(), $case);
            }
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('A MySQL join needs a table in FROM to join.');

        $database->query()->crossJoin('b')->toSql();
    }

    public function testGroupsOrdersLimitsAndUnites(): void
    {
        $database = self::database();
        $query = $database->table('orders')
            ->select('customer_id')
            ->selectRaw('SUM(total) AS spent')
            ->groupBy('customer_id', Expression::raw('YEAR(placed_at)'))
            ->having('spent', '>', 100)
            ->orHaving(Expression::raw('COUNT(*)'), '>=', 3)
            ->havingRaw('MAX(total) < ?', [
                500,
            ])
            ->orderBy('spent', 'desc')
            ->orderByDesc('customer_id')
            ->orderByRaw('FIELD(customer_id, ?, ?)', [
                7,
                8,
            ])
            ->limit(10)
            ->offset(20);

        self::assertQuery(
            'SELECT `customer_id`, SUM(total) AS spent FROM `orders` GROUP BY `customer_id`, YEAR(placed_at)'
            . ' HAVING `spent` > ? OR COUNT(*) >= ? AND MAX(total) < ? ORDER BY `spent` DESC, `customer_id` DESC,'
            . ' FIELD(customer_id, ?, ?) LIMIT ? OFFSET ?',
            [
                100,
                3,
                500,
                7,
                8,
                10,
                20,
            ],
            $query,
        );
        self::assertQuery(
            '(SELECT `id` FROM `a` WHERE `x` = ? LIMIT ?) UNION (SELECT `id` FROM `b`) UNION ALL (SELECT `id` FROM `c`'
            . ' WHERE `y` = ?)',
            [
                1,
                5,
                2,
            ],
            $database->table('a')->select('id')->where('x', 1)->limit(5)
                ->union($database->table('b')->select('id'))
                ->unionAll($database->table('c')->select('id')->where('y', 2)),
        );
    }

    public function testRefusesInvalidOrdersAndLimits(): void
    {
        $database = self::database();

        foreach ([
            'A MySQL order direction must be ASC or DESC.' => static fn() => $database->table('t')->orderBy('a', 'UP'),
            'A MySQL query limit must not be negative.'    => static fn() => $database->table('t')->limit(-1),
            'A MySQL query offset must not be negative.'   => static fn() => $database->table('t')->offset(-1),
        ] as $message => $build) {
            try {
                $build();
                self::fail('The builder must refuse: ' . $message);
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('A MySQL query offset needs a limit.');

        $database->table('t')->offset(5)->toSql();
    }

    public function testLocksTheRowsItReads(): void
    {
        $database = self::database();

        self::assertQuery(
            'SELECT * FROM `jobs` WHERE `state` = ? LIMIT ? FOR UPDATE SKIP LOCKED',
            [
                'queued',
                1,
            ],
            $database->table('jobs')->where('state', 'queued')->limit(1)->lockForUpdate()->skipLocked(),
        );
        self::assertQuery(
            'SELECT * FROM `jobs` FOR SHARE NOWAIT',
            [],
            $database->table('jobs')->sharedLock()->noWait(),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('skipLocked() and noWait() need lockForUpdate() or sharedLock() first.');

        $database->table('jobs')->skipLocked();
    }

    public function testEveryMethodLeavesTheQueryItWasCalledOnUnchanged(): void
    {
        $base = self::database()->table('tickets')->where('state', 'open');
        $mine = $base->where('owner', 'me');
        $recent = $base->orderByDesc('id')->limit(5);

        self::assertQuery('SELECT * FROM `tickets` WHERE `state` = ?', [
            'open',
        ], $base);
        self::assertQuery('SELECT * FROM `tickets` WHERE `state` = ? AND `owner` = ?', [
            'open',
            'me',
        ], $mine);
        self::assertQuery('SELECT * FROM `tickets` WHERE `state` = ? ORDER BY `id` DESC LIMIT ?', [
            'open',
            5,
        ], $recent);
    }

    /** @throws Throwable When the query fails otherwise than refusing the write */
    public function testRefusesAnUpdateOrDeleteWithoutAConditionBeforeAnyStatement(): void
    {
        $query = self::database()->table('tickets');

        foreach ([
            'update' => static fn() => $query->update([
                'state' => 'closed',
            ]),
            'increment' => static fn() => $query->increment('views'),
            'decrement' => static fn() => $query->decrement('views'),
            'delete'    => $query->delete(...),
        ] as $case => $write) {
            try {
                $write();
                self::fail('The builder must refuse the ' . $case . ' without a condition.');
            } catch (LogicException $exception) {
                self::assertSame(
                    'A MySQL update or delete without a condition needs ->all().',
                    $exception->getMessage(),
                );
            }
        }
    }

    /** @throws Throwable When the query fails otherwise than refusing the write */
    public function testRefusesWritesWithoutATableAndRowsItCannotInsert(): void
    {
        $database = self::database();

        foreach ([
            'A MySQL insert needs at least one row.' => static fn() => $database->table('t')
                ->insert([]),
            'Each row of a MySQL insert must hold values keyed by column.' => static fn() => $database->table('t')
                ->insert([
                    [
                        1,
                        2,
                    ],
                ]),
            'Every row of a MySQL insert must have the same columns.' => static fn() => $database->table('t')
                ->insert([
                    [
                        'a' => 1,
                    ],
                    [
                        'b' => 2,
                    ],
                ]),
            'insertGetId() inserts one row keyed by column.' => static fn() => $database->table('t')
                ->insertGetId([
                    [
                        'a' => 1,
                    ],
                ]),
            'A MySQL update needs values keyed by column.' => static fn() => $database->table('t')
                ->where('id', 1)->update([]),
            'A MySQL upsert needs at least one column to update, or null for all.' => static fn() => $database
                ->table('t')->upsert([
                    'a' => 1,
                ], []),
        ] as $message => $write) {
            try {
                $write();
                self::fail('The builder must refuse: ' . $message);
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'A MySQL insert, update, or delete needs a table; a query from a derived table or from none writes'
            . ' nothing.',
        );

        $database->query()->fromSub($database->table('t'), 'd')->where('id', 1)->delete();
    }

    /** @throws Throwable When the query fails otherwise than refusing the chunks */
    public function testRefusesChunksOfAnOrderedOrLimitedQuery(): void
    {
        $query = self::database()->table('tickets');

        try {
            $query->chunkById(0, static fn(): null => null);
            self::fail('A chunk size below 1 must be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('A MySQL chunk size must be at least 1.', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'chunkById() and lazyById() order and limit the query themselves; leave out orderBy(), limit(), and'
            . ' offset().',
        );

        $query->orderBy('id')->lazyById(10)->current();
    }

    /**
     * @param list<mixed> $bindings
     */
    private static function assertQuery(string $sql, array $bindings, QueryBuilder $query): void
    {
        self::assertSame($sql, $query->toSql());
        self::assertSame($bindings, $query->bindings());
    }

    /** A database whose connection is never established, which compiling a query does not need. */
    private static function database(): Database
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));

        return new Database(new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC')));
    }
}
