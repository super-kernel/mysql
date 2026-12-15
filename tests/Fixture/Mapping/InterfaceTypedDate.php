<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Mapping;

use DateTimeInterface;
use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('entities')]
final class InterfaceTypedDate
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('happened_at')]
    public DateTimeInterface $happenedAt;
}
