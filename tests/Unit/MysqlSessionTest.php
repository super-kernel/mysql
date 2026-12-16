<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Mysql\Tests\Fixture\RecordingPool;
use SuperKernel\Mysql\Tests\Fixture\UnreadableMysql;
use Throwable;

final class MysqlSessionTest extends TestCase
{
    /** @throws Throwable When finishing the session fails */
    public function testDiscardsAConnectionThatIsNotEstablishedOnce(): void
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));
        $session = new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC'));

        $session->finish();
        $session->finish();

        self::assertSame([
            $pool->connection,
        ], $pool->discarded);
        self::assertSame([], $pool->released);
    }

    public function testReportsAConnectionThatIsNotEstablished(): void
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));

        $this->expectException(MysqlConnectionException::class);
        $this->expectExceptionMessageIs('The MySQL connection is not established.');

        new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC'))->pdo();
    }

    /** @throws Throwable When finishing the session fails */
    public function testRefusesAccessAfterItFinished(): void
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));
        $session = new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC'));
        $session->finish();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The MySQL session has already finished.');

        $session->pdo();
    }

    /** @throws Throwable When finishing the session or the fixture's reflection fails */
    public function testDiscardsAConnectionWhoseStateCannotBeRead(): void
    {
        $connection = new MysqlConnection(MysqlOptions::create());
        new ReflectionProperty(MysqlConnection::class, 'pdo')->setValue(
            $connection,
            new ReflectionClass(UnreadableMysql::class)->newInstanceWithoutConstructor(),
        );
        $pool = new RecordingPool($connection);

        new MysqlSession($connection, $pool, new DateTimeZone('UTC'))->finish();

        self::assertSame([
            $connection,
        ], $pool->discarded);
        self::assertSame([], $pool->released);
    }

    /** @throws Throwable When finishing fails with anything but the injected discard failure */
    public function testPropagatesAFailedDiscard(): void
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));
        $cause = new RuntimeException('cleanup failed');
        $pool->discardFailure = $cause;

        try {
            new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC'))->finish();
            self::fail('The discard failure must propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame($cause, $exception);
        }
    }
}
