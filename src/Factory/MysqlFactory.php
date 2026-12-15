<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Factory;

use SuperKernel\Attribute\Provider;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Pool\MysqlPool;
use Throwable;

/** Retrieves the current coroutine's databases from the MySQL pool using stable application configuration. */
#[Provider(MysqlFactory::class)]
final readonly class MysqlFactory
{
    public function __construct(private MysqlPool $pool, private MysqlOptionLoader $config)
    {
    }

    /**
     * @return Database The coroutine's database for the named item; null selects the default item
     *
     * @throws Throwable When configuration validation or connection acquisition fails
     */
    public function get(?string $name = null): Database
    {
        return $this->pool->get($this->config->get($name));
    }
}
