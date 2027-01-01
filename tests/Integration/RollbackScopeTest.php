<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use LogicException;
use RuntimeException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Exception\TransactionCallbackException;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Testing\RollbackScope;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use Swoole\Coroutine;
use Throwable;

/** Covers the rollback scope that undoes what a test runs on a coroutine's database. */
final class RollbackScopeTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testTheScopeRollsBackEveryWriteAlsoThoseThatTheCodeCommitted(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            self::createTable($database, 'scope_rows');

            $scope = RollbackScope::begin($database);
            $database->execute('INSERT INTO scope_rows VALUES (1)');
            $database->transaction(static function (Database $database): void {
                $database->table('scope_rows')->insert([
                    'id' => 2,
                ]);
            });

            self::assertSame($database, $pool->get($config), 'Code in the coroutine gets the scope\'s database.');
            self::assertSame(2, $database->scalar('SELECT COUNT(*) FROM scope_rows'));
            self::assertSame(0, self::countElsewhere($pool, $config, 'scope_rows'));

            $scope->rollBack();

            self::assertSame(0, $database->scalar('SELECT COUNT(*) FROM scope_rows'));
            self::assertFalse($database->inTransaction());

            // The database runs outside a scope again, so its writes commit.
            $database->execute('INSERT INTO scope_rows VALUES (3)');
            self::assertSame(1, self::countElsewhere($pool, $config, 'scope_rows'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheCodeSeesItsOwnTransactionsOnlyAndCannotEndTheScope(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            self::createTable($database, 'scope_levels');

            RollbackScope::run($database, static function (Database $database): void {
                self::assertFalse($database->inTransaction());
                self::assertSame(0, $database->transactionLevel());

                $refusals = [];

                foreach ([
                    $database->commit(...),
                    $database->rollBack(...),
                ] as $step) {
                    try {
                        $step();
                    } catch (LogicException $exception) {
                        $refusals[] = $exception->getMessage();
                    }
                }

                self::assertSame([
                    'No MySQL transaction is active.',
                    'No MySQL transaction is active.',
                ], $refusals);

                $levels = $database->transaction(static fn(Database $database): array => [
                    $database->inTransaction(),
                    $database->transactionLevel(),
                    $database->transaction(static fn(Database $database): int => $database->transactionLevel()),
                ]);

                self::assertSame([
                    true,
                    1,
                    2,
                ], $levels);

                $database->beginTransaction();
                $database->execute('INSERT INTO scope_levels VALUES (1)');
                $database->rollBack();
                $database->beginTransaction();
                $database->execute('INSERT INTO scope_levels VALUES (2)');
                $database->commit();

                self::assertSame([
                    [
                        'id' => 2,
                    ],
                ], $database->select('SELECT id FROM scope_levels'));
            });

            self::assertSame(0, self::countElsewhere($pool, $config, 'scope_levels'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testCallbacksBehaveAsOutsideTheScopeAndTheScopesRollbackRunsTheRollBackCallbacksOfWhatItUndoes(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $log = [];

            $scope = RollbackScope::begin($database);
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'commit outside a transaction';
            });
            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'rollback outside a transaction';
            });

            self::assertSame([
                'commit outside a transaction',
            ], $log);

            $database->transaction(static function (Database $database) use (&$log): void {
                $database->afterCommit(static function () use (&$log, $database): void {
                    $log[] = 'outer commit, in transaction: ' . ($database->inTransaction() ? 'yes' : 'no');
                });
                $database->afterRollBack(static function () use (&$log): void {
                    $log[] = 'rollback of the committed transaction';
                });
                $database->transaction(static function (Database $database) use (&$log): void {
                    $database->afterCommit(static function () use (&$log): void {
                        $log[] = 'inner commit';
                    });
                });

                self::assertSame([
                    'commit outside a transaction',
                ], $log, 'A released savepoint of the code commits nothing yet.');
            });

            self::assertSame([
                'commit outside a transaction',
                'outer commit, in transaction: no',
                'inner commit',
            ], $log);

            $database->beginTransaction();
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'dropped commit';
            });
            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'rollback of the rolled back transaction';
            });
            $database->rollBack();
            $log[] = 'scope rolls back';

            $scope->rollBack();

            self::assertSame([
                'commit outside a transaction',
                'outer commit, in transaction: no',
                'inner commit',
                'rollback of the rolled back transaction',
                'scope rolls back',
                'rollback outside a transaction',
                'rollback of the committed transaction',
            ], $log);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testRunRollsBackAfterAFailureAndTheTransactionsLeftOpenWithTheirCallbacksInnermostFirst(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            self::createTable($database, 'scope_failed');
            $log = [];
            $cause = new RuntimeException('test failed');

            try {
                RollbackScope::run($database, static function (Database $database) use (&$log, $cause): never {
                    $database->beginTransaction();
                    $database->execute('INSERT INTO scope_failed VALUES (1)');
                    $database->afterRollBack(static function () use (&$log): void {
                        $log[] = 'outer';
                    });
                    $database->beginTransaction();
                    $database->afterRollBack(static function () use (&$log): void {
                        $log[] = 'inner';
                    });

                    throw $cause;
                });
                self::fail('run() must raise the failure of its callback.');
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertSame([
                'inner',
                'outer',
            ], $log);
            self::assertSame(0, $database->transactionLevel());
            self::assertSame(0, $database->scalar('SELECT COUNT(*) FROM scope_failed'));

            $result = RollbackScope::run($database, static function (Database $database): string {
                $database->execute('INSERT INTO scope_failed VALUES (2)');

                return 'result';
            });

            self::assertSame('result', $result);
            self::assertSame(0, self::countElsewhere($pool, $config, 'scope_failed'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAScopeOpensOnlyOutsideATransactionAndAnotherScopeAndRollsBackOnce(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $refusals = [];

            $database->transaction(static function (Database $database) use (&$refusals): void {
                try {
                    RollbackScope::begin($database);
                } catch (LogicException $exception) {
                    $refusals[] = $exception->getMessage();
                }
            });

            $scope = RollbackScope::begin($database);

            try {
                RollbackScope::begin($database);
            } catch (LogicException $exception) {
                $refusals[] = $exception->getMessage();
            }

            $scope->rollBack();

            try {
                $scope->rollBack();
            } catch (LogicException $exception) {
                $refusals[] = $exception->getMessage();
            }

            $next = RollbackScope::begin($database);

            try {
                $scope->rollBack();
            } catch (LogicException $exception) {
                $refusals[] = $exception->getMessage();
            }

            self::assertSame([
                'A rollback scope must begin outside a MySQL transaction.',
                'A rollback scope is already open on this MySQL database.',
                'The rollback scope has already been rolled back.',
                'The rollback scope has already been rolled back.',
            ], $refusals);

            $next->rollBack();
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testOnlyTheOwningCoroutineBeginsOrRollsBackAScope(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            self::createTable($database, 'scope_owned');
            $scope = RollbackScope::begin($database);
            $database->execute('INSERT INTO scope_owned VALUES (1)');
            $refusals = [];

            self::inCoroutine(static function () use ($database, $scope, &$refusals): void {
                foreach ([
                    static fn() => RollbackScope::begin($database),
                    $scope->rollBack(...),
                ] as $step) {
                    try {
                        $step();
                    } catch (LogicException $exception) {
                        $refusals[] = $exception->getMessage();
                    }
                }
            });

            self::assertSame([
                'The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.',
                'The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.',
            ], $refusals);
            self::assertSame(1, $database->scalar('SELECT COUNT(*) FROM scope_owned'), 'The scope stays open.');

            $scope->rollBack();

            self::assertSame(0, $database->scalar('SELECT COUNT(*) FROM scope_owned'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAStatementThatCommitsImplicitlyEndsTheScopeLoudly(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            self::createTable($database, 'scope_implicit');
            $database->execute('DROP TABLE IF EXISTS scope_implicit_other');

            $scope = RollbackScope::begin($database);
            $database->execute('INSERT INTO scope_implicit VALUES (1)');
            $database->execute('CREATE TABLE scope_implicit_other (id INT)');

            try {
                $database->execute('INSERT INTO scope_implicit VALUES (2)');
                self::fail('A scope whose transaction the server ended must refuse its statements.');
            } catch (MysqlQueryException $exception) {
                self::assertSame('25000', $exception->sqlState);
            }

            try {
                $scope->rollBack();
                self::fail('The rollback of a scope whose transaction the server ended must say so.');
            } catch (MysqlQueryException $exception) {
                self::assertSame('25000', $exception->sqlState);
                self::assertSame(
                    'The MySQL server ended the rollback scope\'s transaction, such as on a deadlock or with a'
                    . ' statement that commits implicitly; what the scope ran before an implicit commit stays'
                    . ' committed.',
                    $exception->getMessage(),
                );
            }

            self::assertSame(1, self::countElsewhere($pool, $config, 'scope_implicit'));
            self::assertSame(0, $database->transactionLevel());
            $database->execute('DROP TABLE scope_implicit_other');
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testFailingRollBackCallbacksAreRaisedTogetherAfterTheScopeRolledBack(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            self::createTable($database, 'scope_callbacks');
            $first = new RuntimeException('first');
            $second = new RuntimeException('second');

            $scope = RollbackScope::begin($database);
            $database->execute('INSERT INTO scope_callbacks VALUES (1)');

            foreach ([
                $first,
                $second,
            ] as $failure) {
                $database->afterRollBack(static function () use ($failure): never {
                    throw $failure;
                });
            }

            try {
                $scope->rollBack();
                self::fail('The rollback must raise the failures of its callbacks.');
            } catch (TransactionCallbackException $exception) {
                self::assertFalse($exception->committed);
                self::assertSame([
                    $first,
                    $second,
                ], $exception->failures);
            }

            self::assertSame(0, $database->scalar('SELECT COUNT(*) FROM scope_callbacks'));
            self::assertFalse($database->inTransaction());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheEndOfACoroutineWithAScopeOpenRollsItBack(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            self::createTable($pool->get($config), 'scope_abandoned');
            $log = [];

            self::inCoroutine(static function () use ($pool, $config, &$log): void {
                $database = $pool->get($config);
                RollbackScope::begin($database);
                $database->execute('INSERT INTO scope_abandoned VALUES (1)');
                $database->afterRollBack(static function () use (&$log): void {
                    $log[] = 'rollback';
                });
            });

            self::assertSame([
                'rollback',
            ], $log);
            self::assertSame(0, self::countElsewhere($pool, $config, 'scope_abandoned'));
        });
    }

    /** @throws Throwable When a statement fails */
    private static function createTable(Database $database, string $table): void
    {
        $database->execute('DROP TABLE IF EXISTS ' . $table);
        $database->execute('CREATE TABLE ' . $table . ' (id INT PRIMARY KEY)');
    }

    /**
     * Count the table's rows on another coroutine's connection, which sees only committed rows.
     *
     * @throws Throwable When the statement fails
     */
    private static function countElsewhere(MysqlPool $pool, MysqlConfig $config, string $table): int
    {
        $count = 0;
        self::inCoroutine(static function () use ($pool, $config, $table, &$count): void {
            $count = (int) $pool->get($config)->scalar('SELECT COUNT(*) FROM ' . $table);
        });

        return $count;
    }

    /**
     * Run the closure in a child coroutine and wait until that coroutine ended.
     *
     * @param Closure(): void $use
     *
     * @throws Throwable When the closure fails
     */
    private static function inCoroutine(Closure $use): void
    {
        $failure = null;

        Coroutine::join([
            Coroutine::create(static function () use ($use, &$failure): void {
                try {
                    $use();
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            }),
        ]);

        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * @param Closure(MysqlPool, MysqlConfig): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withPool(Closure $test): void
    {
        $config = MysqlServer::config(capacity: 3);
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($test, $pool, $config): void {
            try {
                $test($pool, $config);
            } finally {
                $pool->close();
            }
        });
    }
}
