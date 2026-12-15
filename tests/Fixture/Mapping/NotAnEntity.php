<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Mapping;

use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;

final class NotAnEntity
{
    #[Id]
    #[Column]
    public ?int $id = null;
}
