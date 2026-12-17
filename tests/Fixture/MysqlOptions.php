<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Factory\MysqlConnectionFactory;
use SuperKernel\Pool\Capacity\CoroutineCapacity;
use SuperKernel\Pool\Config\PoolOption;
use SuperKernel\Pool\Constants\HealthCheckMode;

use function max;

final class MysqlOptions
{
    public static function create(
        string          $host = '127.0.0.1',
        int             $port = 3306,
        ?string         $database = 'superkernel_test',
        string          $username = 'root',
        ?string         $password = null,
        string          $charset = 'utf8mb4',
        ?string         $collation = null,
        ?string         $timezone = null,
        int             $connectTimeout = 1,
        ?float          $statementTimeout = null,
        int             $maxConnections = 2,
        float           $waitTimeout = 0.5,
        HealthCheckMode $healthChecks = HealthCheckMode::OnBorrowAndReturn,
    ): MysqlConfig
    {
        return new MysqlConfig(
            poolOption: new PoolOption(
                factory: new MysqlConnectionFactory(),
                capacity: new CoroutineCapacity(max(1, $maxConnections)),
                maxConnections: $maxConnections,
                waitTimeout: $waitTimeout,
                healthChecks: $healthChecks,
            ),
            host: $host,
            port: $port,
            database: $database,
            username: $username,
            password: $password,
            charset: $charset,
            collation: $collation,
            timezone: $timezone,
            connectTimeout: $connectTimeout,
            statementTimeout: $statementTimeout,
        );
    }
}
