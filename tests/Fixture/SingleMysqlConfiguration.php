<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use SuperKernel\Attribute\Configuration;
use SuperKernel\Contract\MultipleConfigInterface;
use SuperKernel\Mysql\Config\MysqlConfig;

#[Configuration(MysqlConfig::class)]
final class SingleMysqlConfiguration implements MultipleConfigInterface
{
    public string $host = 'mysql-service-that-does-not-exist.invalid';

    public int $calls = 0;

    #[Configuration]
    public function connection(): MysqlConfig
    {
        ++$this->calls;

        return MysqlOptions::create(host: $this->host);
    }
}
