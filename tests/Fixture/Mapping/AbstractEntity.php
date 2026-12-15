<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Mapping;

use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('abstract_entities')]
abstract class AbstractEntity
{
    #[Id]
    #[Column]
    public ?int $id = null;
}
