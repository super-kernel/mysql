<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Mysql\Statement\BoundedCommand;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Mysql\Tests\Fixture\RecordingPool;

use const INF;
use const NAN;

final class BoundedCommandTest extends TestCase
{
    /** @return iterable<string, array{float}> */
    public static function invalidTimeouts(): iterable
    {
        yield 'zero' => [
            0.0,
        ];
        yield 'negative' => [
            -1.0,
        ];
        yield 'below a millisecond' => [
            0.0009,
        ];
        yield 'infinite' => [
            INF,
        ];
        yield 'no number' => [
            NAN,
        ];
    }

    #[DataProvider('invalidTimeouts')]
    public function testRefusesAnInvalidTimeoutBeforeTheCommand(float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'A MySQL statement timeout must be a finite number of seconds and at least 0.001.',
        );

        BoundedCommand::run($this->session(), $timeout, static fn(): never => self::fail('Nothing may run.'));
    }

    public function testWithoutATimeoutTheCommandRunsWithoutAskingTheServer(): void
    {
        self::assertSame('done', BoundedCommand::run($this->session(), null, static fn(): string => 'done'));
    }

    public function testTheTimeoutOfTheSessionAppliesWithoutOneOfTheCommand(): void
    {
        $this->expectException(MysqlConnectionException::class);
        $this->expectExceptionMessageIs('The MySQL connection is not established.');

        // Only a command with a timeout asks for the server thread, which this session has no connection for.
        BoundedCommand::run($this->session(1.0), null, static fn(): string => 'done');
    }

    public function testReportsAFailureWithinTheTimeoutAsItIs(): void
    {
        $session = $this->session();
        $cause = new PDOException('There is no active transaction');

        try {
            BoundedCommand::run($session, null, static fn(): never => throw $cause);
            self::fail('The failure must propagate.');
        } catch (MysqlQueryException $exception) {
            self::assertSame($cause, $exception->getPrevious());
            self::assertSame('HY000', $exception->sqlState);
            self::assertFalse($session->aborted());
        }
    }

    private function session(?float $statementTimeout = null): MysqlSession
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));

        return new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC'), $statementTimeout);
    }
}
