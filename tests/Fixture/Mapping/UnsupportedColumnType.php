<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Mapping;

use DateTime;
use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('entities')]
final class UnsupportedColumnType
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public DateTime $changedAt;
}
