<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Support;

use PHPUnit\Framework\Assert;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;

use function getenv;

/** Describes the disposable MySQL server that MYSQL_TEST_PORT names, and skips a test without one. */
final class MysqlServer
{
    public static function config(
        int     $maxConnections = 2,
        ?string $timezone = null,
        ?string $collation = null,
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

        $password = getenv('MYSQL_TEST_PASSWORD');

        return MysqlOptions::create(
            host: getenv('MYSQL_TEST_HOST') ?: '127.0.0.1',
            port: (int) $port,
            database: getenv('MYSQL_TEST_DATABASE') ?: 'superkernel_test',
            username: getenv('MYSQL_TEST_USERNAME') ?: 'root',
            password: false === $password ? null : $password,
            collation: $collation,
            timezone: $timezone,
            maxConnections: $maxConnections,
        );
    }
}
