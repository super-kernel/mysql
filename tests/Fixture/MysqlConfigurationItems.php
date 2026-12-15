<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use SuperKernel\Attribute\Configuration;
use SuperKernel\Contract\MultipleConfigInterface;
use SuperKernel\Mysql\Config\MysqlConfig;

#[Configuration(MysqlConfig::class)]
final class MysqlConfigurationItems implements MultipleConfigInterface
{
    public int $archivePort = 3306;

    /** @var array<string, int> */
    public array $calls = [];

    #[Configuration(default: true)]
    public function primary(): MysqlConfig
    {
        $this->calls['primary'] = ($this->calls['primary'] ?? 0) + 1;

        return MysqlOptions::create();
    }

    #[Configuration]
    public function archive(): MysqlConfig
    {
        $this->calls['archive'] = ($this->calls['archive'] ?? 0) + 1;

        return MysqlOptions::create(port: $this->archivePort, database: 'archive');
    }
}
