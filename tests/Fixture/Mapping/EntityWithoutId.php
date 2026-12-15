<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Mapping;

use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Table;

#[Table('entities')]
final class EntityWithoutId
{
    #[Column]
    public string $name;
}
