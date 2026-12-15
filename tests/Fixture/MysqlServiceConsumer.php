<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use SuperKernel\Mysql\EntityManager;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;

final readonly class MysqlServiceConsumer
{
    public function __construct(public MysqlFactory $factory, public MysqlPool $pool, public EntityManager $entities)
    {
    }
}
