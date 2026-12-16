<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use DateTimeZone;
use PDOException;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Mysql\Statement\QueryFailure;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Mysql\Tests\Fixture\RecordingPool;

final class QueryFailureTest extends TestCase
{
    public function testCarriesTheSqlStateAndErrorNumberOfTheCause(): void
    {
        $cause = new PDOException(
            "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'app.missing' doesn't exist",
        );
        $cause->errorInfo = [
            '42S02',
            1146,
            "Table 'app.missing' doesn't exist",
        ];

        $failure = QueryFailure::from($this->session(), $cause);

        self::assertSame($cause->getMessage(), $failure->getMessage());
        self::assertSame('42S02', $failure->sqlState);
        self::assertSame(1146, $failure->driverCode);
        self::assertSame($cause, $failure->getPrevious());
    }

    public function testReportsTheGeneralSqlStateWhenTheCauseHasNone(): void
    {
        $failure = QueryFailure::from($this->session(), new PDOException('There is no active transaction'));

        self::assertSame('HY000', $failure->sqlState);
        self::assertNull($failure->driverCode);
    }

    private function session(): MysqlSession
    {
        $pool = new RecordingPool(new MysqlConnection(MysqlOptions::create()));

        return new MysqlSession($pool->connection, $pool, new DateTimeZone('UTC'));
    }
}
