<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use ReflectionProperty;
use RuntimeException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Mysql\Tests\Fixture\FailingConnectionFactory;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Mysql\Tests\Fixture\RecordingPool;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Pool\Capacity\CoroutineCapacity;
use SuperKernel\Pool\Config\PoolOption;
use SuperKernel\Pool\Exception\PoolException;
use Swoole\Coroutine;
use Swoole\Runtime;
use Throwable;

use function spl_object_id;

use const SWOOLE_HOOK_TCP;
use const SWOOLE_HOOK_UNIX;

final class MysqlPoolTest extends CoroutineTestCase
{
    private const string HOOK_REQUIRED = 'A coroutine can use MySQL only with Swoole\'s socket hooks, or each query'
        . ' blocks its thread; enable them with the server setting hook_flags or Swoole\Runtime::enableCoroutine(),'
        . ' such as SWOOLE_HOOK_ALL.';

    /** @throws Throwable When borrowing fails otherwise */
    public function testBorrowsOnlyInsideACoroutine(): void
    {
        $this->expectException(PoolException::class);
        $this->expectExceptionMessageIs('MySQL connection acquisition requires an active Swoole coroutine.');

        new MysqlPool()->get(MysqlOptions::create());
    }

    /** @throws Throwable When borrowing fails otherwise */
    public function testValidatesAnItemBeforeOpeningAConnection(): void
    {
        $pool = new MysqlPool();

        $this->expectException(InvalidMysqlConfigurationException::class);
        $this->expectExceptionMessageIs('The MySQL TCP port must be between 1 and 65535.');

        $this->runCoroutine(static function () use ($pool): void {
            $pool->get(MysqlOptions::create(port: 0));
        });
    }

    /** @throws Throwable When borrowing or finishing a session fails */
    public function testEachCoroutineHoldsOneDatabasePerItem(): void
    {
        $primary = MysqlOptions::create();
        $archive = MysqlOptions::create(database: 'archive');
        $owner = new MysqlPool();
        $primaryPool = $this->record($owner, $primary);
        $archivePool = $this->record($owner, $archive);

        $this->runCoroutine(static function () use ($owner, $primary, $archive): void {
            $database = $owner->get($primary);
            $child = null;
            Coroutine::join([
                Coroutine::create(static function () use ($owner, $primary, &$child): void {
                    $child = $owner->get($primary);
                }),
            ]);

            self::assertSame($database, $owner->get($primary));
            self::assertNotSame($database, $owner->get($archive));
            self::assertInstanceOf(Database::class, $child);
            self::assertNotSame($database, $child);
        });

        self::assertSame([
            $primaryPool->connection,
            $primaryPool->connection,
        ], $primaryPool->discarded, 'The child and the parent coroutine each returned their connection.');
        self::assertSame([
            $archivePool->connection,
        ], $archivePool->discarded);
        $owner->close();
    }

    /** @throws Throwable When borrowing or finishing a session fails */
    public function testTheFactoryBorrowsForTheNamedItem(): void
    {
        $primary = MysqlOptions::create();
        $archive = MysqlOptions::create(database: 'archive');
        $owner = new MysqlPool();
        $primaryPool = $this->record($owner, $primary);
        $archivePool = $this->record($owner, $archive);
        $factory = new MysqlFactory($owner, new MysqlOptionLoader(new ConfigurationRegistry([
            'primary' => $primary,
            'archive' => $archive,
        ])));

        $this->runCoroutine(static function () use ($factory): void {
            self::assertSame($factory->get(), $factory->get('primary'));
            self::assertNotSame($factory->get(), $factory->get('archive'));
        });

        self::assertCount(1, $primaryPool->discarded);
        self::assertCount(1, $archivePool->discarded);
        $owner->close();
    }

    /** @throws Throwable When borrowing or finishing a session fails */
    public function testADatabaseCannotOutliveItsCoroutine(): void
    {
        $config = MysqlOptions::create();
        $owner = new MysqlPool();
        $this->record($owner, $config);
        $database = null;

        $this->runCoroutine(static function () use ($owner, $config, &$database): void {
            $database = $owner->get($config);
        });
        self::assertInstanceOf(Database::class, $database);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The MySQL session has already finished.');

        $database->select('SELECT 1');
    }

    /** @throws Throwable When borrowing or finishing a session fails */
    public function testAnotherCoroutineCannotUseTheDatabase(): void
    {
        $config = MysqlOptions::create();
        $owner = new MysqlPool();
        $this->record($owner, $config);

        $this->runCoroutine(static function () use ($owner, $config): void {
            $database = $owner->get($config);
            $refusal = null;
            Coroutine::join([
                Coroutine::create(static function () use ($database, &$refusal): void {
                    try {
                        $database->execute('DELETE FROM members');
                    } catch (LogicException $exception) {
                        $refusal = $exception;
                    }
                }),
            ]);

            self::assertInstanceOf(LogicException::class, $refusal);
            self::assertSame(
                'The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.',
                $refusal->getMessage(),
            );
        });
        $owner->close();
    }

    /** @throws Throwable When borrowing, finishing a session, or shutdown fails otherwise */
    public function testADeferredCleanupFailureSurfacesThroughTheNextBorrowOnce(): void
    {
        $config = MysqlOptions::create();
        $owner = new MysqlPool();
        $pool = $this->record($owner, $config);
        $cause = new RuntimeException('cleanup failed');
        $pool->discardFailure = $cause;

        $this->runCoroutine(static function () use ($owner, $config): void {
            $owner->get($config);
        });
        $pool->discardFailure = null;
        $this->runCoroutine(static function () use ($owner, $config, $cause): void {
            try {
                $owner->get($config);
                self::fail('The deferred cleanup failure must reach the next borrower.');
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertInstanceOf(Database::class, $owner->get($config));
        });
        $owner->close();
    }

    /** @throws Throwable When borrowing or finishing a session fails */
    public function testShutdownReportsAPendingCleanupFailureOnce(): void
    {
        $config = MysqlOptions::create();
        $owner = new MysqlPool();
        $pool = $this->record($owner, $config);
        $cause = new RuntimeException('cleanup failed');
        $pool->discardFailure = $cause;

        $this->runCoroutine(static function () use ($owner, $config): void {
            $owner->get($config);
        });

        try {
            $owner->close();
            self::fail('Shutdown must report the pending cleanup failure.');
        } catch (RuntimeException $exception) {
            self::assertSame($cause, $exception);
        }

        $owner->close();
        self::assertTrue($pool->isClosed());
    }

    /** @throws Throwable When borrowing fails otherwise */
    public function testAClosedPoolLendsNothing(): void
    {
        $config = MysqlOptions::create();
        $owner = new MysqlPool();
        $owner->close();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The MySQL pool is closed.');

        $this->runCoroutine(static function () use ($owner, $config): void {
            $owner->get($config);
        });
    }

    /** @throws Throwable When borrowing fails otherwise */
    public function testAPoolOptionServesOneItem(): void
    {
        $owner = new MysqlPool();
        $poolOption = new PoolOption(new FailingConnectionFactory(), new CoroutineCapacity(1), 1);
        $first = new MysqlConfig($poolOption);
        $second = new MysqlConfig($poolOption, port: 2);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('A pool option cannot be reused with another MySQL configuration item.');

        $this->runCoroutine(static function () use ($owner, $first, $second): void {
            try {
                $owner->get($first);
                self::fail('The factory cannot create a connection.');
            } catch (RuntimeException $exception) {
                self::assertSame('The connection cannot be created.', $exception->getMessage());
            }

            $owner->get($second);
        });
    }

    /** @throws Throwable When borrowing fails otherwise */
    public function testRefusesToLendAnEstablishedConnectionWithoutTheSocketHook(): void
    {
        $config = MysqlOptions::create();
        $owner = new MysqlPool();
        $pool = $this->record($owner, $config);

        $this->runCoroutine(static function () use ($owner, $config): void {
            $flags = Runtime::getHookFlags();
            Runtime::setHookFlags(SWOOLE_HOOK_UNIX);

            try {
                $owner->get($config);
                self::fail('Lending without the socket hook of the host must be refused.');
            } catch (MysqlConnectionException $exception) {
                self::assertSame(self::HOOK_REQUIRED, $exception->getMessage());
            } finally {
                Runtime::setHookFlags($flags);
            }
        });

        self::assertSame(0, $pool->acquisitions, 'Nothing was borrowed.');
        $owner->close();
    }

    /** @throws Throwable When borrowing fails otherwise */
    public function testRefusesToConnectWithoutTheSocketHookOfTheHost(): void
    {
        $owner = new MysqlPool();

        $this->runCoroutine(static function () use ($owner): void {
            $flags = Runtime::getHookFlags();

            try {
                foreach ([
                    SWOOLE_HOOK_UNIX => MysqlOptions::create(port: 1),
                    SWOOLE_HOOK_TCP  => MysqlOptions::create(host: 'localhost'),
                ] as $hook => $config) {
                    Runtime::setHookFlags($hook);

                    try {
                        $owner->get($config);
                        self::fail('Connecting without the socket hook of the host must be refused.');
                    } catch (MysqlConnectionException $exception) {
                        self::assertSame(self::HOOK_REQUIRED, $exception->getMessage());
                    }
                }
            } finally {
                Runtime::setHookFlags($flags);
            }
        });
    }

    /** Serve the item's borrows from a pool that records what its sessions return. */
    private function record(MysqlPool $owner, MysqlConfig $config): RecordingPool
    {
        $recording = new RecordingPool(new MysqlConnection($config));
        $pools = new ReflectionProperty(MysqlPool::class, 'pools');
        $pools->setValue($owner, [
            spl_object_id($config->poolOption) => $recording,
        ] + $pools->getValue($owner));

        return $recording;
    }
}
