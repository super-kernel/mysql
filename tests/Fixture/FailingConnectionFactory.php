<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use RuntimeException;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Pool\Contract\ConnectionFactoryInterface;
use SuperKernel\Pool\Contract\ConnectionInterface;

/** @implements ConnectionFactoryInterface<MysqlConnection> */
final class FailingConnectionFactory implements ConnectionFactoryInterface
{
    public function create(): ConnectionInterface
    {
        throw new RuntimeException('The connection cannot be created.');
    }
}
