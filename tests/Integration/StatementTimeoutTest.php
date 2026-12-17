<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use Pdo\Mysql;
use SuperKernel\Mysql\Connection\PdoConnector;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use SuperKernel\Mysql\Tests\Support\SilentProxy;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

use function microtime;

/** Covers what a statement that outlives its timeout leaves behind, here and at the server. */
final class StatementTimeoutTest extends CoroutineTestCase
{
    private const string CLOSED = 'The MySQL connection was closed when a statement took longer than its timeout; another'
        . ' coroutine gets a new one.';

    /** A statement that keeps the server busy for many seconds unless it is ended there */
    private const string BUSY = "BENCHMARK(100000000, SHA2('x', 256)) = 0";

    /** @throws Throwable When a statement or the pool fails */
    public function testTheTimeoutOfTheItemEndsAStatementHereAndAtTheServer(): void
    {
        $config = MysqlServer::config(statementTimeout: 0.3);

        $this->withPool(static function (MysqlPool $pool, Mysql $observer) use ($config): void {
            $first = 0;
            self::inCoroutine(static function () use ($pool, $config, $observer, &$first): void {
                $database = $pool->get($config);
                $first = (int) $database->scalar('SELECT CONNECTION_ID()');

                self::assertTimesOut('0.3', static fn(): mixed => $database->scalar('SELECT ' . self::BUSY));
                self::assertThreadEnds($observer, $first);
                self::assertClosed(static fn(): mixed => $database->scalar('SELECT 1'));
                self::assertClosed(static fn(): string => $database->lastInsertId());
                self::assertClosed(static function () use ($database): void {
                    $database->beginTransaction();
                });
            });
            self::inCoroutine(static function () use ($pool, $config, &$first): void {
                self::assertNotSame($first, $pool->get($config)->scalar('SELECT CONNECTION_ID()'));
            });
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheTimeoutOfAStatementReplacesTheOneOfTheItem(): void
    {
        $bounded = MysqlServer::config(statementTimeout: 0.2);
        $unbounded = MysqlServer::config();

        $this->withPool(static function (MysqlPool $pool) use ($bounded, $unbounded): void {
            $ids = [];

            for ($borrower = 1; 2 >= $borrower; ++$borrower) {
                self::inCoroutine(static function () use ($pool, $bounded, &$ids): void {
                    $database = $pool->get($bounded);

                    self::assertSame(0, $database->scalar('SELECT SLEEP(0.4)', timeout: 5.0));
                    $ids[] = $database->scalar('SELECT CONNECTION_ID()');
                });
            }

            self::assertSame($ids[0], $ids[1], 'A statement within its timeout leaves the connection reusable.');

            foreach ([
                static fn(Database $database): array => $database->select('SELECT SLEEP(30)', [], 0.2),
                static fn(Database $database): ?array => $database->selectOne('SELECT SLEEP(30)', [], 0.2),
                static fn(Database $database): mixed => $database->scalar('SELECT SLEEP(30)', [], 0.2),
                static fn(Database $database): int => $database->execute('DO SLEEP(30)', [], 0.2),
            ] as $statement) {
                self::inCoroutine(static function () use ($pool, $unbounded, $statement): void {
                    $database = $pool->get($unbounded);

                    self::assertSame(0, $database->scalar('SELECT SLEEP(0.3)'), 'The item sets no limit.');
                    self::assertTimesOut('0.2', static fn(): mixed => $statement($database));
                });
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testATimeoutRollsTheTransactionBackAndReleasesItsLocks(): void
    {
        $config = MysqlServer::config(statementTimeout: 0.3);

        $this->withPool(static function (MysqlPool $pool, Mysql $observer) use ($config): void {
            self::createRows($observer);

            self::inCoroutine(static function () use ($pool, $config, $observer): void {
                $database = $pool->get($config);
                $database->beginTransaction();
                $database->execute('UPDATE timeout_rows SET value = 1 WHERE id = 1');
                $database->beginTransaction();

                self::assertTimesOut('0.3', static fn(): mixed => $database->scalar('SELECT ' . self::BUSY));

                $start = microtime(true);
                self::assertSame(1, $observer->exec('UPDATE timeout_rows SET value = value + 10 WHERE id = 1'));
                self::assertLessThan(1.0, microtime(true) - $start, 'The server released the lock at once.');
                self::assertSame(10, self::read($observer, 'SELECT value FROM timeout_rows WHERE id = 1'));

                foreach ([
                    static fn(): mixed => $database->scalar('SELECT 1'),
                    static function () use ($database): void {
                        $database->beginTransaction();
                    },
                    static function () use ($database): void {
                        $database->commit();
                    },
                ] as $command) {
                    try {
                        $command();
                        self::fail('A transaction that timed out must run nothing more.');
                    } catch (MysqlQueryException $exception) {
                        self::assertSame('25000', $exception->sqlState);
                    }
                }

                $database->rollBack();
                self::assertSame(1, $database->transactionLevel());
                $database->rollBack();
                self::assertSame(0, $database->transactionLevel());
                self::assertClosed(static fn(): mixed => $database->scalar('SELECT 1'));
            });
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testATransactionCallbackReportsTheTimeoutOfItsStatement(): void
    {
        $config = MysqlServer::config(statementTimeout: 0.2);

        $this->withPool(static function (MysqlPool $pool) use ($config): void {
            self::inCoroutine(static function () use ($pool, $config): void {
                $database = $pool->get($config);

                self::assertTimesOut('0.2', static fn(): mixed => $database->transaction(
                    static fn(Database $database): mixed => $database->transaction(
                        static fn(Database $database): mixed => $database->scalar('SELECT SLEEP(30)'),
                    ),
                ));
                self::assertFalse($database->inTransaction());
            });
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAWriteThatTimesOutIsEndedBeforeItIsStored(): void
    {
        $config = MysqlServer::config(statementTimeout: 0.3);

        $this->withPool(static function (MysqlPool $pool, Mysql $observer) use ($config): void {
            self::createRows($observer);

            self::inCoroutine(static function () use ($pool, $config, $observer): void {
                $database = $pool->get($config);
                $id = (int) $database->scalar('SELECT CONNECTION_ID()');

                self::assertTimesOut('0.3', static fn(): int => $database->execute(
                    'UPDATE timeout_rows SET value = 7 WHERE id = 1 AND ' . self::BUSY,
                ));
                self::assertThreadEnds($observer, $id);
                self::assertSame(0, self::read($observer, 'SELECT value FROM timeout_rows WHERE id = 1'));
            });
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testRowsThatArriveTooSlowlyNeverReachTheNextStatement(): void
    {
        $config = MysqlServer::config();

        $this->withPool(static function (MysqlPool $pool, Mysql $observer) use ($config): void {
            self::createRows($observer);

            self::inCoroutine(static function () use ($pool, $config): void {
                $database = $pool->get($config);

                self::assertTimesOut('0.5', static fn(): array => $database->select(
                    "SELECT REPEAT('x', 40000), SLEEP(0.2) FROM timeout_rows",
                    timeout: 0.5,
                ));
                self::assertClosed(static fn(): mixed => $database->scalar('SELECT 1'));
            });
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheTimeoutOfTheItemCoversACommit(): void
    {
        $config = MysqlServer::config(statementTimeout: 0.3);

        $this->withPool(static function (MysqlPool $pool, Mysql $observer) use ($config): void {
            self::createRows($observer);

            self::inCoroutine(static function () use ($pool, $config, $observer): void {
                $database = $pool->get($config);
                $id = (int) $database->scalar('SELECT CONNECTION_ID()');
                $database->beginTransaction();
                $database->execute('UPDATE timeout_rows SET value = 7 WHERE id = 1');
                // The global read lock holds every commit back.
                $observer->exec('FLUSH TABLES WITH READ LOCK');

                try {
                    self::assertTimesOut('0.3', static function () use ($database): void {
                        $database->commit();
                    });
                    self::assertTrue($database->inTransaction(), 'It stays open here until it is rolled back.');
                    $database->rollBack();
                    self::assertThreadEnds($observer, $id);
                } finally {
                    $observer->exec('UNLOCK TABLES');
                }

                self::assertSame(0, self::read($observer, 'SELECT value FROM timeout_rows WHERE id = 1'));
            });
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testASilentNetworkHoldsNoCoroutineBeyondTheTimeouts(): void
    {
        $direct = MysqlServer::config();

        $this->withPool(static function (MysqlPool $pool) use ($direct): void {
            $proxy = new SilentProxy($direct->host, $direct->port);

            try {
                $config = MysqlServer::config(statementTimeout: 0.3, proxy: $proxy->port);
                $borrowed = new Channel(1);
                $idle = new Channel(1);
                Coroutine::create(static function () use ($pool, $config, $borrowed, $idle): void {
                    $database = $pool->get($config);
                    $borrowed->push(true);
                    $idle->push($database->scalar('SELECT SLEEP(0.1)'));
                });
                $borrowed->pop(5);

                self::inCoroutine(static function () use ($pool, $config, $idle, $proxy): void {
                    $database = $pool->get($config);
                    $database->scalar('SELECT 1');
                    self::assertSame(0, $idle->pop(5));
                    $proxy->silence();

                    self::assertTimesOut('0.3', static fn(): mixed => $database->scalar('SELECT 1'));
                });

                // The other connection is idle, and borrowing it checks its health before the pool connects anew.
                self::inCoroutine(static function () use ($pool, $config): void {
                    $start = microtime(true);

                    try {
                        $pool->get($config);
                        self::fail('A silent server lends no connection.');
                    } catch (MysqlConnectionException $exception) {
                        self::assertSame(
                            'Connecting to MySQL took longer than its connect timeout of 1 s.',
                            $exception->getMessage(),
                        );
                        self::assertLessThan(2.5, microtime(true) - $start);
                    }
                });
            } finally {
                $proxy->close();
            }
        });
    }

    /** @param Closure(): mixed $command */
    private static function assertTimesOut(string $seconds, Closure $command): void
    {
        $start = microtime(true);

        try {
            $command();
            self::fail('The command must time out.');
        } catch (MysqlQueryException $exception) {
            self::assertSame(
                'A MySQL statement took longer than its timeout of ' . $seconds . ' s; its connection is closed.',
                $exception->getMessage(),
            );
            self::assertSame('HYT00', $exception->sqlState);
            self::assertNull($exception->driverCode);
            self::assertEqualsWithDelta((float) $seconds, microtime(true) - $start, 0.5);
        }
    }

    /** @param Closure(): mixed $command */
    private static function assertClosed(Closure $command): void
    {
        try {
            $command();
            self::fail('A connection that a timeout closed must refuse further use.');
        } catch (MysqlConnectionException $exception) {
            self::assertSame(self::CLOSED, $exception->getMessage());
        }
    }

    /** Left alone, the server runs a statement on for seconds after its client has gone. */
    private static function assertThreadEnds(Mysql $observer, int $id): void
    {
        $start = microtime(true);

        do {
            $threads = self::read($observer, 'SELECT COUNT(*) FROM information_schema.processlist WHERE id = ' . $id);
        } while (0 !== $threads && 1.0 > microtime(true) - $start && Coroutine::sleep(0.02));

        self::assertSame(0, $threads, 'The server must end the statement and its connection.');
    }

    private static function read(Mysql $observer, string $sql): mixed
    {
        $statement = $observer->query($sql);

        return false === $statement ? null : $statement->fetchColumn();
    }

    private static function createRows(Mysql $observer): void
    {
        $observer->exec('DROP TABLE IF EXISTS timeout_rows');
        $observer->exec('CREATE TABLE timeout_rows (id INT PRIMARY KEY, value INT NOT NULL)');
        $observer->exec('INSERT INTO timeout_rows VALUES (1, 0), (2, 0), (3, 0), (4, 0), (5, 0)');
    }

    /**
     * @param Closure(): void $test
     *
     * @throws Throwable When the test fails
     */
    private static function inCoroutine(Closure $test): void
    {
        $failure = null;

        Coroutine::join([
            Coroutine::create(static function () use ($test, &$failure): void {
                try {
                    $test();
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
     * @param Closure(MysqlPool, Mysql): void $test Gets a connection outside the pool that watches the server
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withPool(Closure $test): void
    {
        $config = MysqlServer::config();
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($test, $pool, $config): void {
            try {
                $test($pool, PdoConnector::connect($config));
            } finally {
                $pool->close();
            }
        });
    }
}
