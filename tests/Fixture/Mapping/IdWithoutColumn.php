<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Mapping;

use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('entities')]
final class IdWithoutColumn
{
    #[Id]
    public ?int $id = null;
}
