<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use Closure;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use SuperKernel\Pool\Constants\HealthCheckMode;
use Swoole\Coroutine;
use Throwable;

/** Covers whether a connection returns to the pool for the next coroutine when its coroutine ends. */
final class ConnectionLifecycleTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testTheNextCoroutineReusesACleanConnection(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $first = self::connectionOf($pool, $config, static function (Database $database): void {
                try {
                    $database->select('SELECT * FROM lifecycle_missing');
                } catch (MysqlQueryException) {
                    // A failed statement leaves the connection usable.
                }
            });

            self::assertSame($first, self::connectionOf($pool, $config));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnUnfinishedTransactionIsRolledBackWithItsConnection(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $count = null;
            $first = self::connectionOf($pool, $config, static function (Database $database): void {
                $database->execute('DROP TABLE IF EXISTS lifecycle_rows');
                $database->execute('CREATE TABLE lifecycle_rows (id INT PRIMARY KEY)');
                $database->beginTransaction();
                $database->execute('INSERT INTO lifecycle_rows VALUES (1)');
            });
            $second = self::connectionOf($pool, $config, static function (Database $database) use (&$count): void {
                $count = $database->scalar('SELECT COUNT(*) FROM lifecycle_rows');
            });

            self::assertNotSame($first, $second);
            self::assertSame(0, $count);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testNativeAccessRetiresTheConnection(): void
    {
        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config): void {
            $first = self::connectionOf($pool, $config, static function (Database $database): void {
                $database->pdo()->exec('SET @marker = 1');
            });

            self::assertNotSame($first, self::connectionOf($pool, $config));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testALostConnectionIsRetired(): void
    {
        $killer = MysqlServer::config();
        // Without health checks, only the retirement of the session keeps the dead connection from being reused.
        $config = MysqlServer::config(healthChecks: HealthCheckMode::Manual);

        $this->withPool(static function (MysqlPool $pool, MysqlConfig $config) use ($killer): void {
            $first = self::connectionOf($pool, $config, static function (
                Database $database,
            ) use ($pool, $killer): void {
                // MySQL 9 accepts dynamic parameters only in DML statements.
                $pool->get($killer)->execute('KILL ' . (int) $database->scalar('SELECT CONNECTION_ID()'));

                try {
                    $database->scalar('SELECT 1');
                    self::fail('A killed connection must fail.');
                } catch (MysqlQueryException $exception) {
                    self::assertContains($exception->driverCode, [
                        2006,
                        2013,
                    ]);
                }
            });

            self::assertNotSame($first, self::connectionOf($pool, $config));
        }, $config);
    }

    /**
     * Use a database in a child coroutine, wait until it has returned its connection, and report the connection's id.
     *
     * @param Closure(Database): void|null $use
     *
     * @throws Throwable When borrowing or using the database fails
     */
    private static function connectionOf(MysqlPool $pool, MysqlConfig $config, ?Closure $use = null): int
    {
        $connection = 0;
        $failure = null;

        Coroutine::join([
            Coroutine::create(static function () use ($pool, $config, $use, &$connection, &$failure): void {
                try {
                    $database = $pool->get($config);
                    $connection = (int) $database->scalar('SELECT CONNECTION_ID()');

                    if (null !== $use) {
                        $use($database);
                    }
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            }),
        ]);

        if (null !== $failure) {
            throw $failure;
        }

        return $connection;
    }

    /**
     * @param Closure(MysqlPool, MysqlConfig): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withPool(Closure $test, ?MysqlConfig $config = null): void
    {
        $config ??= MysqlServer::config();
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
