<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use DateTimeImmutable;
use LogicException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Query\Expression;
use SuperKernel\Mysql\Query\JoinClause;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Mysql\Tests\Fixture\Query\TicketState;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_column;
use function array_merge;
use function array_unique;
use function count;
use function iterator_to_array;
use function sort;

/** Covers the query builder against a MySQL server. */
final class QueryBuilderTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testReadsWithConditionsJoinsAndSubqueries(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');

            self::assertSame([
                'A1',
                'B1',
            ], $tickets->where('state', 'open')
                ->where(static fn(QueryBuilder $group): QueryBuilder => $group
                    ->where('owner_id', 1)
                    ->orWhere('total', '>', '50.00'))
                ->orderBy('code')
                ->pluck('code'));

            self::assertSame([
                [
                    'code' => 'A1',
                    'name' => 'ann',
                ],
                [
                    'code' => 'C1',
                    'name' => null,
                ],
            ], $database->table('builder_tickets', 't')
                ->select('t.code', 'o.name')
                ->leftJoin('builder_owners AS o', static fn(JoinClause $join): JoinClause => $join
                    ->on('o.id', '=', 't.owner_id')
                    ->where('o.active', true))
                ->whereIn('t.code', [
                    'A1',
                    'C1',
                ])
                ->orderBy('t.code')
                ->get());

            $active = $database->table('builder_owners')->select('id')->where('active', true);

            self::assertSame([
                'A1',
                'A2',
                'A3',
                'B1',
            ], $tickets->whereIn('owner_id', $active)->orderBy('code')->pluck('code'));
            self::assertSame([
                'ann',
                'bob',
            ], $database->table('builder_owners', 'o')
                ->whereExists(
                    $database->table('builder_tickets')->whereColumn('owner_id', '=', 'o.id')->where('state', 'open'),
                )
                ->orderBy('name')
                ->pluck('name'));
            self::assertSame([
                'B1',
            ], $tickets->where(
                'total',
                '>',
                $database->table('builder_tickets')->selectRaw('AVG(total)'),
            )->pluck('code'));

            $spent = $database->table('builder_tickets')
                ->select('owner_id')
                ->selectRaw('SUM(total) AS spent')
                ->whereNotNull('owner_id')
                ->groupBy('owner_id');

            self::assertSame([
                'ann' => '25.00',
                'bob' => '90.00',
                'cid' => '25.00',
            ], $database->table('builder_owners', 'o')
                ->joinSub($spent, 's', 's.owner_id', '=', 'o.id')
                ->orderBy('o.name')
                ->pluck('s.spent', 'o.name'));
            self::assertSame(3, $database->query()->fromSub($spent, 'per_owner')->count());
            self::assertSame([
                'A1',
                'B1',
                'C1',
            ], $database->query()->fromSub(
                $tickets->select('code')->where('code', 'A1')
                    ->union($tickets->select('code')->where('code', 'like', 'B%'))
                    ->unionAll($tickets->select('code')->where('code', 'C1')),
                'codes',
            )->orderBy('code')->pluck('code'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAggregatesPaginatesAndReadsSingleValues(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');

            self::assertSame(5, $tickets->count());
            self::assertSame('140.00', $tickets->sum('total'));
            self::assertSame('28.000000', $tickets->avg('total'));
            self::assertSame('70.00', $tickets->max('total'));
            self::assertSame('5.00', $tickets->min('total'));
            self::assertNull($tickets->where('code', 'none')->max('total'));
            self::assertTrue($tickets->where('state', 'closed')->exists());
            self::assertFalse($tickets->where('code', 'none')->exists());
            self::assertSame('B1', $tickets->orderByDesc('total')->value('code'));
            self::assertSame('A2', $tickets->where('state', 'closed')->first()['code'] ?? null);
            self::assertNull($tickets->where('code', 'none')->first());
            self::assertSame([
                'A1' => '20.00',
                'A2' => '5.00',
            ], $tickets->where('owner_id', 1)->where('code', '<', 'A3')->orderBy('code')->pluck('total', 'code'));

            $page = $tickets->orderBy('code')->paginate(2, 2);

            self::assertSame(5, $page->total);
            self::assertSame(3, $page->lastPage());
            self::assertSame([
                'A3',
                'B1',
            ], array_column($page->items, 'code'));
            self::assertSame([], $tickets->orderBy('code')->paginate(2, 4)->items);

            $states = $tickets->select('state')->selectRaw('COUNT(*) AS tickets')->groupBy('state')->orderBy('state')
                ->paginate(1);

            self::assertSame(2, $states->total);
            self::assertSame([
                [
                    'state'   => 'closed',
                    'tickets' => 2,
                ],
            ], $states->items);

            try {
                $tickets->limit(1)->paginate(1);
                self::fail('paginate() must refuse a limited query.');
            } catch (LogicException $exception) {
                self::assertSame(
                    'paginate() limits the query itself; leave out limit() and offset().',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testReadsInChunksOrderedByKey(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');
            $tickets->insert([
                [
                    'code'     => 'D1',
                    'title'    => 'more',
                    'state'    => 'open',
                    'total'    => '1.00',
                    'owner_id' => 2,
                ],
                [
                    'code'     => 'D2',
                    'title'    => 'more',
                    'state'    => 'open',
                    'total'    => '1.00',
                    'owner_id' => 3,
                ],
            ]);

            $sizes = [];

            self::assertTrue($tickets->chunkById(3, static function (array $rows) use (&$sizes): void {
                $sizes[] = count($rows);
            }));
            self::assertSame([
                3,
                3,
                1,
            ], $sizes);

            $seen = 0;

            self::assertFalse($tickets->chunkById(2, static function (array $rows) use (&$seen): bool {
                $seen += count($rows);

                return false;
            }));
            self::assertSame(2, $seen);

            // Without grouping, "owner 1 OR owner 2 AND id > ?" would return owner 1's rows on every chunk.
            $ids = [];
            $tickets->where('owner_id', 1)->orWhere('owner_id', 2)->chunkById(
                2,
                static function (array $rows) use (&$ids): void {
                    $ids = array_merge($ids, array_column($rows, 'id'));
                },
            );

            self::assertSame(count($ids), count(array_unique($ids)));
            self::assertCount(5, $ids);

            $codes = array_column(iterator_to_array($database->table('builder_tickets', 't')
                ->select('t.id AS tid', 't.code')
                ->where('t.state', 'open')
                ->lazyById(2, 't.id', 'tid'), false), 'code');
            sort($codes);

            self::assertSame([
                'A1',
                'A3',
                'B1',
                'D1',
                'D2',
            ], $codes);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testWritesRows(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');

            self::assertSame('6', $tickets->insertGetId([
                'code'  => 'E1',
                'title' => 'new',
                'state' => 'open',
                'total' => '3.50',
            ]));
            self::assertSame(1, $tickets->insertIgnore([
                [
                    'code'  => 'E1',
                    'title' => 'duplicate',
                    'state' => 'open',
                    'total' => '0.00',
                ],
                [
                    'code'  => 'E2',
                    'title' => 'new',
                    'state' => 'open',
                    'total' => '0.00',
                ],
            ]));
            self::assertSame(2, $database->table('builder_archive')->insertUsing([
                'code',
                'title',
            ], $tickets->select('code', 'title')->where('state', 'closed')));

            try {
                $tickets->update([
                    'state' => 'closed',
                ]);
                self::fail('An update without a condition must be refused.');
            } catch (LogicException $exception) {
                self::assertSame(
                    'A MySQL update or delete without a condition needs ->all().',
                    $exception->getMessage(),
                );
            }

            self::assertSame(1, $tickets->where('code', 'E1')->update([
                'title' => Expression::raw('CONCAT(title, ?)', [
                    '!',
                ]),
                'state' => TicketState::Closed,
            ]));
            self::assertSame(0, $tickets->where('code', 'E1')->update([
                'state' => 'closed',
            ]));
            self::assertSame(2, $tickets->whereIn('code', [
                'A1',
                'A2',
            ])->increment('views', 5, [
                'title' => 'seen',
            ]));
            self::assertSame(1, $tickets->where('code', 'A1')->decrement('views', 2));
            self::assertSame([
                'A1' => 3,
                'A2' => 5,
            ], $tickets->where('title', 'seen')->orderBy('code')->pluck('views', 'code'));

            self::assertSame(1, $database->table('builder_tickets', 't')
                ->join('builder_owners AS o', 'o.id', '=', 't.owner_id')
                ->where('o.active', false)
                ->update([
                    't.title' => 'orphaned',
                ]));
            self::assertSame(1, $database->table('builder_tickets', 't')
                ->join('builder_owners AS o', 'o.id', '=', 't.owner_id')
                ->where('o.active', false)
                ->delete());
            self::assertSame('new!', $tickets->where('code', 'E1')->value('title'));
            self::assertSame(6, $tickets->all()->delete());
            self::assertSame(0, $tickets->count());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testUpsertsWithTheInsertedRowAsAnAlias(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');
            $row = [
                'code'  => 'F1',
                'title' => 'first',
                'state' => 'open',
                'total' => '1.00',
            ];

            self::assertSame(1, $tickets->upsert($row));
            self::assertSame(2, $tickets->upsert([
                'title' => 'renamed',
            ] + $row));
            self::assertSame(0, $tickets->upsert([
                'title' => 'renamed',
            ] + $row));
            self::assertSame(3, $tickets->upsert([
                [
                    'title' => 'ignored',
                ] + $row,
                [
                    'code'  => 'F2',
                    'title' => 'second',
                    'state' => 'open',
                    'total' => '2.00',
                ],
            ], [
                'total',
                'views' => Expression::raw('views + 1'),
            ]));
            self::assertSame([
                [
                    'code'  => 'F1',
                    'title' => 'renamed',
                    'total' => '1.00',
                    'views' => 1,
                ],
                [
                    'code'  => 'F2',
                    'title' => 'second',
                    'total' => '2.00',
                    'views' => 0,
                ],
            ], $tickets->select(
                'code',
                'title',
                'total',
                'views',
            )->where('code', 'like', 'F%')->orderBy('code')->get());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testUpsertsReadTheRowUnqualifiedAndTheInsertedValueWithItsPrefix(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');
            $rows = [
                [
                    'code'  => 'H1',
                    'title' => 'first',
                    'state' => 'open',
                    'total' => '1.00',
                ],
                [
                    'code'  => 'H2',
                    'title' => 'second',
                    'state' => 'open',
                    'total' => '2.00',
                ],
            ];

            self::assertSame(2, $tickets->upsert($rows));
            // The statement inserts total, yet the unqualified name is the row's current total.
            self::assertSame(4, $tickets->upsert($rows, [
                'total' => Expression::raw('total + ?', [
                    '10.00',
                ]),
            ]));
            // Each row adds its own inserted total.
            self::assertSame(4, $tickets->upsert([
                [
                    'total' => '5.00',
                ] + $rows[0],
                [
                    'total' => '7.00',
                ] + $rows[1],
            ], [
                'total' => Expression::raw('total + new_total'),
                'title' => Expression::raw("CONCAT(title, '/', new_code)"),
            ]));
            self::assertSame([
                [
                    'code'  => 'H1',
                    'title' => 'first/H1',
                    'total' => '16.00',
                ],
                [
                    'code'  => 'H2',
                    'title' => 'second/H2',
                    'total' => '19.00',
                ],
            ], $tickets->select('code', 'title', 'total')->where('code', 'like', 'H%')->orderBy('code')->get());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testBindsValuesOfEveryType(): void
    {
        $this->withDatabase(static function (Database $database): void {
            self::seed($database);
            $tickets = $database->table('builder_tickets');
            $openedAt = new DateTimeImmutable('2026-12-30 10:15:00.250000');
            $tickets->insert([
                'code'      => 'G1',
                'title'     => 'typed',
                'state'     => TicketState::Open,
                'total'     => 12.5,
                'ratio'     => 0.1 + 0.2,
                'opened_at' => $openedAt,
                'owner_id'  => null,
            ]);

            self::assertSame([
                'state'     => 'open',
                'total'     => '12.50',
                'ratio'     => 0.30000000000000004,
                'opened_at' => '2026-12-30 10:15:00.250000',
                'owner_id'  => null,
            ], $tickets->select('state', 'total', 'ratio', 'opened_at', 'owner_id')->where('code', 'G1')->first());
            self::assertSame('G1', $tickets
                ->where('state', TicketState::Open)
                ->where('opened_at', $openedAt)
                ->where('ratio', 0.1 + 0.2)
                ->whereNull('owner_id')
                ->value('code'));
            self::assertSame(2, $database->table('builder_owners')->where('active', true)->count());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testLocksRowsForUpdateOrShare(): void
    {
        $this->withDatabase(static function (Database $database, MysqlPool $pool, MysqlConfig $config): void {
            self::seed($database);
            $locked = new Channel(1);
            $checked = new Channel(1);
            $outcome = [];
            $failure = null;

            Coroutine::join([
                Coroutine::create(static function () use ($pool, $config, $locked, $checked, &$failure): void {
                    try {
                        $pool->get(
                            $config,
                        )->transaction(static function (Database $database) use ($locked, $checked): void {
                            $database->table('builder_tickets')->where('id', 1)->lockForUpdate()->first();
                            $locked->push(true);
                            $checked->pop(10.0);
                        });
                    } catch (Throwable $exception) {
                        $failure = $exception;
                        $locked->push(false);
                    }
                }),
                Coroutine::create(static function () use (
                    $pool,
                    $config,
                    $locked,
                    $checked,
                    &$outcome,
                    &$failure,
                ): void {
                    try {
                        if (true !== $locked->pop(10.0)) {
                            return;
                        }

                        $pool->get($config)->transaction(static function (Database $database) use (&$outcome): void {
                            $tickets = $database->table('builder_tickets')->whereIn('id', [
                                1,
                                2,
                            ]);
                            $outcome['skipped'] = $tickets->lockForUpdate()->skipLocked()->pluck('id');
                            $outcome['shared'] = $tickets->sharedLock()->skipLocked()->pluck('id');

                            try {
                                $database->table('builder_tickets')->where('id', 1)->lockForUpdate()->noWait()->first();
                            } catch (MysqlQueryException $exception) {
                                $outcome['nowait'] = $exception->driverCode;
                            }
                        });
                    } catch (Throwable $exception) {
                        $failure ??= $exception;
                    } finally {
                        $checked->push(true);
                    }
                }),
            ]);

            if (null !== $failure) {
                throw $failure;
            }

            self::assertSame([
                'skipped' => [
                    2,
                ],
                'shared' => [
                    2,
                ],
                'nowait' => 3572,
            ], $outcome);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testPassesItsTimeoutToEachStatement(): void
    {
        $this->withDatabase(static function (Database $database, MysqlPool $pool, MysqlConfig $config): void {
            $sqlState = null;

            Coroutine::join([
                Coroutine::create(static function () use ($pool, $config, &$sqlState): void {
                    try {
                        $pool->get($config)->query()->selectRaw('SLEEP(?)', [
                            2,
                        ])->timeout(0.2)->get();
                    } catch (MysqlQueryException $exception) {
                        $sqlState = $exception->sqlState;
                    }
                }),
            ]);

            self::assertSame('HYT00', $sqlState);
            self::assertSame([
                'n' => 2,
            ], $database->query()->selectRaw('2 AS n')->first());
        });
    }

    /** @throws Throwable When a statement fails */
    private static function seed(Database $database): void
    {
        $database->execute('DROP TABLE IF EXISTS builder_tickets, builder_owners, builder_archive');
        $database->execute(
            'CREATE TABLE builder_owners (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) NOT NULL,'
            . ' active TINYINT(1) NOT NULL)',
        );
        $database->execute(
            'CREATE TABLE builder_tickets (id INT AUTO_INCREMENT PRIMARY KEY, owner_id INT NULL,'
            . ' code VARCHAR(10) NOT NULL UNIQUE, title VARCHAR(50) NOT NULL, state VARCHAR(10) NOT NULL,'
            . ' total DECIMAL(8, 2) NOT NULL, views INT NOT NULL DEFAULT 0, ratio DOUBLE NULL,'
            . ' opened_at DATETIME(6) NULL)',
        );
        $database->execute('CREATE TABLE builder_archive (code VARCHAR(10) NOT NULL, title VARCHAR(50) NOT NULL)');
        $database->table('builder_owners')->insert([
            [
                'name'   => 'ann',
                'active' => true,
            ],
            [
                'name'   => 'bob',
                'active' => true,
            ],
            [
                'name'   => 'cid',
                'active' => false,
            ],
        ]);
        $database->table('builder_tickets')->insert([
            [
                'owner_id' => 1,
                'code'     => 'A1',
                'title'    => 'first',
                'state'    => 'open',
                'total'    => '20.00',
            ],
            [
                'owner_id' => 1,
                'code'     => 'A2',
                'title'    => 'second',
                'state'    => 'closed',
                'total'    => '5.00',
            ],
            [
                'owner_id' => 2,
                'code'     => 'A3',
                'title'    => 'third',
                'state'    => 'open',
                'total'    => '20.00',
            ],
            [
                'owner_id' => 2,
                'code'     => 'B1',
                'title'    => 'large',
                'state'    => 'open',
                'total'    => '70.00',
            ],
            [
                'owner_id' => 3,
                'code'     => 'C1',
                'title'    => 'orphan',
                'state'    => 'closed',
                'total'    => '25.00',
            ],
        ]);
    }

    /**
     * @param Closure(Database, MysqlPool, MysqlConfig): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withDatabase(Closure $test): void
    {
        $config = MysqlServer::config(capacity: 3);
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($test, $pool, $config): void {
            try {
                $test($pool->get($config), $pool, $config);
            } finally {
                $pool->close();
            }
        });
    }
}
