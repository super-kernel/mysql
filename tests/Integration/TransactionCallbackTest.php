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
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use Swoole\Coroutine;
use Throwable;

/** Covers the callbacks that run when a transaction commits or ends without a commit. */
final class TransactionCallbackTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testOutsideATransactionAfterCommitRunsAtOnceAndAfterRollBackIsIgnored(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $log = [];

            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'rollback';
            });
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'commit';
            });

            self::assertSame([
                'commit',
            ], $log);

            $cause = new RuntimeException('callback failed');

            try {
                $database->afterCommit(static function () use ($cause): never {
                    throw $cause;
                });
                self::fail('A callback that runs at once must raise its failure.');
            } catch (TransactionCallbackException $exception) {
                self::assertTrue($exception->committed);
                self::assertSame([
                    $cause,
                ], $exception->failures);
                self::assertSame($cause, $exception->getPrevious());
                self::assertSame(
                    'The MySQL transaction committed, but 1 afterCommit callback failed; the first failed with:'
                    . ' callback failed',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheOutermostCommitRunsTheCommitCallbacksOnceItsRowsAreCommitted(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $database->execute('DROP TABLE IF EXISTS callback_rows');
            $database->execute('CREATE TABLE callback_rows (id INT PRIMARY KEY)');
            $log = [];

            $database->beginTransaction();
            $database->execute('INSERT INTO callback_rows VALUES (1)');
            $database->afterCommit(static function () use (&$log, $database, $pool, $config): void {
                $log[] = 'first, in transaction: ' . ($database->inTransaction() ? 'yes' : 'no') . ', rows seen'
                    . ' elsewhere: ' . self::countElsewhere($pool, $config, 'callback_rows');
            });
            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'rollback';
            });
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'second';
            });

            self::assertSame([], $log);

            $database->commit();

            self::assertSame([
                'first, in transaction: no, rows seen elsewhere: 1',
                'second',
            ], $log);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheOutermostRollbackRunsTheRollBackCallbacksAndDropsTheCommitCallbacks(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $database->execute('DROP TABLE IF EXISTS callback_undone');
            $database->execute('CREATE TABLE callback_undone (id INT PRIMARY KEY)');
            $log = [];

            $database->beginTransaction();
            $database->execute('INSERT INTO callback_undone VALUES (1)');
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'commit';
            });
            $database->afterRollBack(static function () use (&$log, $database): void {
                $log[] = 'rollback, rows: ' . $database->scalar('SELECT COUNT(*) FROM callback_undone');
            });
            $database->rollBack();

            // A later transaction starts without the callbacks of the one before.
            $database->transaction(static fn(Database $database): int => $database->execute(
                'INSERT INTO callback_undone VALUES (2)',
            ));

            self::assertSame([
                'rollback, rows: 0',
            ], $log);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAReleasedSavepointHandsItsCallbacksToTheEnclosingTransaction(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $log = [];

            $database->beginTransaction();
            $database->beginTransaction();
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'inner commit';
            });
            $database->commit();

            self::assertSame([], $log, 'Releasing a savepoint commits nothing yet.');

            $database->commit();

            self::assertSame([
                'inner commit',
            ], $log);

            $database->beginTransaction();
            $database->beginTransaction();
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'dropped commit';
            });
            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'inner rollback';
            });
            $database->commit();
            $database->rollBack();

            self::assertSame([
                'inner commit',
                'inner rollback',
            ], $log);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testRollingBackASavepointRunsItsRollBackCallbacksAndDropsItsCommitCallbacks(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $log = [];

            $database->beginTransaction();
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'outer commit';
            });
            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'outer rollback';
            });
            $database->beginTransaction();
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'inner commit';
            });
            $database->afterRollBack(static function () use (&$log, $database): void {
                $log[] = 'inner rollback at level ' . $database->transactionLevel();
            });
            $database->rollBack();

            self::assertSame([
                'inner rollback at level 1',
            ], $log);

            $database->commit();

            self::assertSame([
                'inner rollback at level 1',
                'outer commit',
            ], $log);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testEveryCallbackRunsAfterAFailureAndTheCommitStands(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $database->execute('DROP TABLE IF EXISTS callback_kept');
            $database->execute('CREATE TABLE callback_kept (id INT PRIMARY KEY)');
            $first = new RuntimeException('first');
            $second = new RuntimeException('second');
            $ran = false;

            try {
                $database->transaction(static function (Database $database) use ($first, $second, &$ran): void {
                    $database->execute('INSERT INTO callback_kept VALUES (1)');
                    $database->afterCommit(static function () use ($first): never {
                        throw $first;
                    });
                    $database->afterCommit(static function () use (&$ran): void {
                        $ran = true;
                    });
                    $database->afterCommit(static function () use ($second): never {
                        throw $second;
                    });
                });
                self::fail('The callback failures must propagate.');
            } catch (TransactionCallbackException $exception) {
                self::assertTrue($exception->committed);
                self::assertSame([
                    $first,
                    $second,
                ], $exception->failures);
                self::assertSame($first, $exception->getPrevious());
            }

            self::assertTrue($ran);
            self::assertFalse($database->inTransaction());
            self::assertSame(1, $database->scalar('SELECT COUNT(*) FROM callback_kept'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAFailedTransactionCallbackRunsTheRollBackCallbacksAndReportsItsOwnFailure(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $cause = new RuntimeException('stop');
            $log = [];

            try {
                $database->transaction(static function (Database $database) use ($cause, &$log): never {
                    $database->afterCommit(static function () use (&$log): void {
                        $log[] = 'commit';
                    });
                    $database->afterRollBack(static function () use (&$log): never {
                        $log[] = 'rollback';

                        throw new RuntimeException('callback failed');
                    });

                    throw $cause;
                });
                self::fail('transaction() must rethrow the failure of its callback.');
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertSame([
                'rollback',
            ], $log);

            $rollBackFailure = new RuntimeException('rollback callback failed');
            $database->beginTransaction();
            $database->afterRollBack(static function () use ($rollBackFailure): never {
                throw $rollBackFailure;
            });

            try {
                $database->rollBack();
                self::fail('rollBack() must raise the failure of a callback.');
            } catch (TransactionCallbackException $exception) {
                self::assertFalse($exception->committed);
                self::assertSame([
                    $rollBackFailure,
                ], $exception->failures);
            }

            self::assertFalse($database->inTransaction());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testADeadlockOfACallbackAfterTheCommitIsNoFailureOfTheTransaction(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $database->execute('DROP TABLE IF EXISTS callback_orders');
            $database->execute('CREATE TABLE callback_orders (id INT AUTO_INCREMENT PRIMARY KEY)');
            $deadlock = new MysqlQueryException('Deadlock found when trying to get lock', '40001', 1213);
            $attempts = 0;
            $outcome = null;

            // The retry loop of the documentation retries only a transaction's own deadlock.
            try {
                for ($attempt = 1; ; ++$attempt) {
                    try {
                        ++$attempts;
                        $database->transaction(static function (Database $database) use ($deadlock): void {
                            $database->execute('INSERT INTO callback_orders VALUES ()');
                            $database->afterCommit(static function () use ($deadlock): never {
                                throw $deadlock;
                            });
                        });

                        break;
                    } catch (MysqlQueryException $exception) {
                        if ('40001' !== $exception->sqlState || 3 === $attempt) {
                            throw $exception;
                        }
                    }
                }
            } catch (TransactionCallbackException $exception) {
                $outcome = $exception;
            }

            self::assertSame(1, $attempts);
            self::assertInstanceOf(TransactionCallbackException::class, $outcome);
            self::assertTrue($outcome->committed);
            self::assertSame($deadlock, $outcome->getPrevious());
            self::assertSame(1, $database->scalar('SELECT COUNT(*) FROM callback_orders'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAServerThatEndsTheTransactionLeavesItToTheRollBackCallbacks(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $database->execute('DROP TABLE IF EXISTS callback_implicit');
            $database->execute('CREATE TABLE callback_implicit (id INT PRIMARY KEY)');
            $log = [];

            $database->beginTransaction();
            $database->afterCommit(static function () use (&$log): void {
                $log[] = 'commit';
            });
            $database->afterRollBack(static function () use (&$log): void {
                $log[] = 'rollback';
            });
            $database->execute('CREATE TABLE IF NOT EXISTS callback_implicit_other (id INT)');

            try {
                $database->commit();
                self::fail('A transaction that the server ended must refuse its commit.');
            } catch (MysqlQueryException $exception) {
                self::assertSame('25000', $exception->sqlState);
            }

            self::assertSame([], $log);

            $database->rollBack();
            $database->execute('DROP TABLE callback_implicit_other');

            self::assertSame([
                'rollback',
            ], $log);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheEndOfACoroutineWithATransactionOpenRunsItsRollBackCallbacks(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $log = [];
            self::inCoroutine(static function () use ($pool, $config, &$log): void {
                $database = $pool->get($config);
                $database->execute('DROP TABLE IF EXISTS callback_abandoned');
                $database->execute('CREATE TABLE callback_abandoned (id INT PRIMARY KEY)');
                $database->beginTransaction();
                $database->execute('INSERT INTO callback_abandoned VALUES (1)');
                $database->afterRollBack(static function () use (&$log): void {
                    $log[] = 'outer';
                });
                $database->afterCommit(static function () use (&$log): void {
                    $log[] = 'commit';
                });
                $database->beginTransaction();
                $database->afterRollBack(static function () use (&$log): void {
                    $log[] = 'inner';
                });
            });

            self::assertSame([
                'inner',
                'outer',
            ], $log);
            self::assertSame(0, self::countElsewhere($pool, $config, 'callback_abandoned'));

            $cause = new RuntimeException('callback failed at the end of the coroutine');
            self::inCoroutine(static function () use ($pool, $config, $cause): void {
                $database = $pool->get($config);
                $database->beginTransaction();
                $database->afterRollBack(static function () use ($cause): never {
                    throw $cause;
                });
            });

            try {
                $pool->get($config);
                self::fail('The next borrow must raise the failure of a callback at the end of a coroutine.');
            } catch (TransactionCallbackException $exception) {
                self::assertFalse($exception->committed);
                self::assertSame([
                    $cause,
                ], $exception->failures);
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testOnlyTheOwningCoroutineAddsCallbacksOrRollsTheTransactionBack(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $database = $pool->get($config);
            $database->beginTransaction();
            $refusals = [];

            self::inCoroutine(static function () use ($database, &$refusals): void {
                foreach ([
                    static fn() => $database->afterCommit(static function (): void {
                    }),
                    static fn() => $database->afterRollBack(static function (): void {
                    }),
                    $database->rollBack(...),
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
                'The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.',
            ], $refusals);
            self::assertSame(1, $database->transactionLevel());

            $database->rollBack();

            $finished = null;
            self::inCoroutine(static function () use ($pool, $config, &$finished): void {
                $finished = $pool->get($config);
            });

            try {
                $finished?->afterCommit(static function (): void {
                });
                self::fail('A database whose coroutine ended must refuse callbacks.');
            } catch (LogicException $exception) {
                self::assertSame('The MySQL session has already finished.', $exception->getMessage());
            }
        });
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
