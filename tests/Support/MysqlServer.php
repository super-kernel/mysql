<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Support;

use PHPUnit\Framework\Assert;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Pool\Constants\HealthCheckMode;

use function filter_var;
use function getenv;
use function str_contains;
use function strtolower;

use const FILTER_VALIDATE_INT;

/**
 * Describes the disposable MySQL server that MYSQL_TEST_PORT names, and skips a test without one. The tests drop and
 * create tables, so the server must be reached over TCP and the database must have "test" in its name.
 */
final class MysqlServer
{
    /** @param int|null $proxy The local port of a proxy to the server; null connects directly */
    public static function config(
        int             $maxConnections = 2,
        ?string         $timezone = null,
        ?string         $collation = null,
        HealthCheckMode $healthChecks = HealthCheckMode::OnBorrowAndReturn,
        ?float          $statementTimeout = null,
        ?int            $proxy = null,
    ): MysqlConfig
    {
        $port = getenv('MYSQL_TEST_PORT');

        if (false === $port || '' === $port) {
            Assert::markTestSkipped(
                'Set MYSQL_TEST_PORT to the TCP port of a disposable MySQL server, with MYSQL_TEST_PASSWORD and, when'
                . ' they differ from 127.0.0.1, root, and superkernel_test, MYSQL_TEST_HOST, MYSQL_TEST_USERNAME, and'
                . ' MYSQL_TEST_DATABASE.',
            );
        }

        $number = filter_var($port, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
                'max_range' => 65535,
            ],
        ]);
        $host = getenv('MYSQL_TEST_HOST') ?: '127.0.0.1';
        $database = getenv('MYSQL_TEST_DATABASE') ?: 'superkernel_test';

        if (false === $number) {
            Assert::fail('MYSQL_TEST_PORT must be a TCP port between 1 and 65535.');
        }

        // mysqlnd reaches localhost through the default Unix socket, which may lead to another server than the port.
        if ('localhost' === strtolower($host)) {
            Assert::fail('MYSQL_TEST_HOST must reach the server over TCP, such as 127.0.0.1, not localhost.');
        }

        if (!str_contains(strtolower($database), 'test')) {
            Assert::fail('MYSQL_TEST_DATABASE must name a disposable database with "test" in its name.');
        }

        $password = getenv('MYSQL_TEST_PASSWORD');

        return MysqlOptions::create(
            host: null === $proxy ? $host : '127.0.0.1',
            port: $proxy ?? $number,
            database: $database,
            username: getenv('MYSQL_TEST_USERNAME') ?: 'root',
            password: false === $password ? null : $password,
            collation: $collation,
            timezone: $timezone,
            statementTimeout: $statementTimeout,
            maxConnections: $maxConnections,
            healthChecks: $healthChecks,
        );
    }
}
