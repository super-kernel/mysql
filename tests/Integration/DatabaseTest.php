<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use Swoole\Coroutine;
use Throwable;

use function ini_get;
use function ini_set;
use function range;

use const INF;

final class DatabaseTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement fails */
    public function testReadsRowsInTheirNativeTypes(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_rows');
            $database->execute(
                'CREATE TABLE database_rows (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL,'
                . ' ratio DOUBLE NULL, price DECIMAL(8, 2) NULL, flag TINYINT(1) NOT NULL, seen_at DATETIME(6) NULL,'
                . ' state VARCHAR(10) NULL, payload JSON NULL)',
            );

            self::assertSame(1, $database->execute(
                'INSERT INTO database_rows (label, ratio, price, flag, seen_at, state, payload)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    'first',
                    0.1 + 0.2,
                    '12.50',
                    true,
                    new DateTimeImmutable('2026-12-01 10:00:00.250000'),
                    MemberStatus::Blocked,
                    '{"team": "core"}',
                ],
            ));
            self::assertSame('1', $database->lastInsertId());
            self::assertSame(1, $database->execute(
                'INSERT INTO database_rows (label, flag) VALUES (:label, :flag)',
                [
                    'label' => 'second',
                    'flag'  => false,
                ],
            ));
            self::assertSame('2', $database->lastInsertId());

            self::assertSame([
                [
                    'id'      => 1,
                    'label'   => 'first',
                    'ratio'   => 0.30000000000000004,
                    'price'   => '12.50',
                    'flag'    => 1,
                    'seen_at' => '2026-12-01 10:00:00.250000',
                    'state'   => 'blocked',
                    'payload' => '{"team": "core"}',
                ],
                [
                    'id'      => 2,
                    'label'   => 'second',
                    'ratio'   => null,
                    'price'   => null,
                    'flag'    => 0,
                    'seen_at' => null,
                    'state'   => null,
                    'payload' => null,
                ],
            ], $database->select('SELECT * FROM database_rows ORDER BY id'));
            self::assertSame([
                'label' => 'second',
            ], $database->selectOne('SELECT label FROM database_rows WHERE id = ?', [
                2,
            ]));
            self::assertNull($database->selectOne('SELECT label FROM database_rows WHERE id = ?', [
                3,
            ]));
            self::assertSame(2, $database->scalar('SELECT COUNT(*) FROM database_rows'));
            self::assertNull($database->scalar('SELECT label FROM database_rows WHERE id = ?', [
                3,
            ]));
            self::assertSame(1, $database->execute('UPDATE database_rows SET flag = ?', [
                true,
            ]), 'Only the row whose value changes counts.');
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testRejectsBindingsItCannotSend(): void
    {
        $this->withDatabase(static function (Database $database): void {
            foreach ([
                'MySQL bindings must be a list for ? placeholders or a map for :name placeholders.' => [
                    1,
                    'name' => 2,
                ],
                'A MySQL binding must be null, a scalar, a DateTimeInterface, or a BackedEnum; stdClass was given.' => [
                    new stdClass(),
                ],
                'A MySQL binding must be a finite float; MySQL stores no INF or NAN.' => [
                    INF,
                ],
            ] as $message => $bindings) {
                try {
                    $database->select('SELECT ?', $bindings);
                    self::fail('The bindings must be refused.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame($message, $exception->getMessage());
                }
            }
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testReportsTheSqlStateAndErrorNumberOfAFailedStatement(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_keys');
            $database->execute('CREATE TABLE database_keys (id INT PRIMARY KEY)');
            $database->execute('INSERT INTO database_keys VALUES (1)');

            foreach ([
                [
                    'SELECT * FROM database_missing',
                    '42S02',
                    1146,
                ],
                [
                    'INSERT INTO database_keys VALUES (1)',
                    '23000',
                    1062,
                ],
                [
                    'SELECT 1; SELECT 2',
                    '42000',
                    1064,
                ],
            ] as [$sql, $sqlState, $driverCode]) {
                try {
                    $database->execute($sql);
                    self::fail('The statement must fail: ' . $sql);
                } catch (MysqlQueryException $exception) {
                    self::assertSame($sqlState, $exception->sqlState);
                    self::assertSame($driverCode, $exception->driverCode);
                }
            }
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testCommitsATransactionOrRollsItBack(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_entries');
            $database->execute('CREATE TABLE database_entries (id INT PRIMARY KEY)');

            self::assertSame('done', $database->transaction(static function (Database $database): string {
                $database->execute('INSERT INTO database_entries VALUES (1)');

                return 'done';
            }));

            $cause = new RuntimeException('stop');

            try {
                $database->transaction(static function (Database $database) use ($cause): never {
                    $database->execute('INSERT INTO database_entries VALUES (2)');

                    throw $cause;
                });
                self::fail('transaction() must rethrow the failure of its callback.');
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertSame([
                [
                    'id' => 1,
                ],
            ], $database->select('SELECT id FROM database_entries'));
            self::assertFalse($database->inTransaction());
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testNestsTransactionsWithSavepoints(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_steps');
            $database->execute('CREATE TABLE database_steps (id INT PRIMARY KEY)');

            $database->transaction(static function (Database $database): void {
                $database->execute('INSERT INTO database_steps VALUES (1)');
                self::assertSame(1, $database->transactionLevel());

                $cause = new RuntimeException('undo the inner step');

                try {
                    $database->transaction(static function (Database $database) use ($cause): never {
                        $database->execute('INSERT INTO database_steps VALUES (2)');
                        self::assertSame(2, $database->transactionLevel());

                        throw $cause;
                    });
                    self::fail('transaction() must rethrow the failure of its callback.');
                } catch (RuntimeException $exception) {
                    self::assertSame($cause, $exception);
                    self::assertSame(1, $database->transactionLevel());
                }

                $database->execute('INSERT INTO database_steps VALUES (3)');
            });

            self::assertSame(0, $database->transactionLevel());
            self::assertSame([
                [
                    'id' => 1,
                ],
                [
                    'id' => 3,
                ],
            ], $database->select('SELECT id FROM database_steps ORDER BY id'));
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testCommitAndRollBackNeedATransaction(): void
    {
        $this->withDatabase(static function (Database $database): void {
            foreach ([
                $database->commit(...),
                $database->rollBack(...),
            ] as $finish) {
                try {
                    $finish();
                    self::fail('Finishing a transaction needs one.');
                } catch (LogicException $exception) {
                    self::assertSame('No MySQL transaction is active.', $exception->getMessage());
                }
            }
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testAStatementThatCommitsImplicitlyEndsTheTransaction(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_implicit');
            $database->execute('CREATE TABLE database_implicit (id INT PRIMARY KEY)');
            $database->beginTransaction();
            $database->execute('INSERT INTO database_implicit VALUES (1)');
            $database->execute('CREATE TABLE IF NOT EXISTS database_implicit_other (id INT)');

            foreach ([
                static fn(): int => $database->execute('INSERT INTO database_implicit VALUES (2)'),
                $database->commit(...),
            ] as $step) {
                try {
                    $step();
                    self::fail('A transaction that the server ended must refuse more work.');
                } catch (MysqlQueryException $exception) {
                    self::assertSame('25000', $exception->sqlState);
                }
            }

            $database->rollBack();
            $database->execute('DROP TABLE database_implicit_other');

            self::assertFalse($database->inTransaction());
            self::assertSame([
                [
                    'id' => 1,
                ],
            ], $database->select('SELECT id FROM database_implicit'));
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testADeadlockedTransactionRunsNothingMoreUntilRolledBack(): void
    {
        $config = MysqlServer::config(maxConnections: 3);
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($pool, $config): void {
            try {
                $database = $pool->get($config);
                $database->execute('DROP TABLE IF EXISTS database_locks');
                $database->execute('CREATE TABLE database_locks (id INT PRIMARY KEY, owner VARCHAR(10) NULL)');
                $database->execute('INSERT INTO database_locks (id) VALUES (1), (2)');
                $outcome = null;

                Coroutine::join([
                    Coroutine::create(static function () use ($pool, $config): void {
                        $pool->get($config)->transaction(static function (Database $database): void {
                            $database->execute('UPDATE database_locks SET owner = ? WHERE id = 1', [
                                'heavy',
                            ]);

                            // InnoDB keeps the transaction that changed more rows and rolls back the other one.
                            foreach (range(101, 150) as $id) {
                                $database->execute('INSERT INTO database_locks (id, owner) VALUES (?, ?)', [
                                    $id,
                                    'heavy',
                                ]);
                            }

                            Coroutine::sleep(0.2);
                            $database->execute('UPDATE database_locks SET owner = ? WHERE id = 2', [
                                'heavy',
                            ]);
                        });
                    }),
                    Coroutine::create(static function () use ($pool, $config, &$outcome): void {
                        try {
                            $pool->get($config)->transaction(static function (Database $database): void {
                                $database->execute('UPDATE database_locks SET owner = ? WHERE id = 2', [
                                    'victim',
                                ]);
                                Coroutine::sleep(0.1);

                                try {
                                    $database->transaction(static fn(Database $database): int => $database->execute(
                                        'UPDATE database_locks SET owner = ? WHERE id = 1',
                                        [
                                            'victim',
                                        ],
                                    ));
                                } catch (MysqlQueryException $exception) {
                                    self::assertSame(1213, $exception->driverCode);
                                }

                                $database->execute('INSERT INTO database_locks (id, owner) VALUES (99, ?)', [
                                    'victim',
                                ]);
                            });
                        } catch (MysqlQueryException $exception) {
                            $outcome = $exception;
                        }
                    }),
                ]);

                self::assertInstanceOf(MysqlQueryException::class, $outcome);
                self::assertSame('25000', $outcome->sqlState);
                self::assertSame([
                    [
                        'id'    => 1,
                        'owner' => 'heavy',
                    ],
                    [
                        'id'    => 2,
                        'owner' => 'heavy',
                    ],
                ], $database->select('SELECT id, owner FROM database_locks WHERE id < 100 ORDER BY id'));
            } finally {
                $pool->close();
            }
        });
    }

    /** @throws Throwable When a statement fails otherwise */
    public function testATransactionCallbackMustEndExactlyTheTransactionsItBegins(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_scopes');
            $database->execute('CREATE TABLE database_scopes (id INT PRIMARY KEY)');
            $database->beginTransaction();
            $database->execute('INSERT INTO database_scopes VALUES (1)');

            foreach ([
                'ends its own transaction' => static function (Database $database): void {
                    $database->rollBack();
                },
                'leaves a transaction open' => static function (Database $database): void {
                    $database->beginTransaction();
                },
            ] as $case => $callback) {
                try {
                    $database->transaction($callback);
                    self::fail('A callback that ' . $case . ' must fail.');
                } catch (LogicException $exception) {
                    self::assertSame(
                        'A transaction() callback must commit or roll back the transactions it begins, and no other.',
                        $exception->getMessage(),
                    );
                }

                self::assertSame(1, $database->transactionLevel(), 'The outer transaction stays open: ' . $case);
            }

            $database->rollBack();

            self::assertSame(0, $database->scalar('SELECT COUNT(*) FROM database_scopes'));
        });
    }

    /** @throws Throwable When a statement fails */
    public function testSendsFloatsExactlyWhateverThePrecisionSettings(): void
    {
        $this->withDatabase(static function (Database $database): void {
            $database->execute('DROP TABLE IF EXISTS database_floats');
            $database->execute('CREATE TABLE database_floats (value DOUBLE NOT NULL)');
            $precision = (string) ini_get('precision');
            $serializePrecision = (string) ini_get('serialize_precision');
            ini_set('precision', '14');
            ini_set('serialize_precision', '14');

            try {
                $database->execute('INSERT INTO database_floats VALUES (?)', [
                    0.1 + 0.2,
                ]);
            } finally {
                ini_set('precision', $precision);
                ini_set('serialize_precision', $serializePrecision);
            }

            self::assertSame(0.1 + 0.2, $database->scalar('SELECT value FROM database_floats'));
        });
    }

    /** @throws Throwable When a statement fails */
    public function testAppliesTheCharsetCollationAndTimeZone(): void
    {
        $config = MysqlServer::config(collation: 'utf8mb4_unicode_ci', timezone: '+08:00');

        $this->withDatabase(static function (Database $database): void {
            self::assertSame([
                'charset'   => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'zone'      => '+08:00',
            ], $database->selectOne(
                'SELECT @@character_set_connection AS charset, @@collation_connection AS collation,'
                . ' @@session.time_zone AS zone',
            ));
        }, $config);
    }

    /**
     * @param Closure(Database): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withDatabase(Closure $test, ?MysqlConfig $config = null): void
    {
        $config ??= MysqlServer::config();
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($test, $pool, $config): void {
            try {
                $test($pool->get($config));
            } finally {
                $pool->close();
            }
        });
    }
}
