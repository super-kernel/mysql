<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Entity;

use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('settings')]
final class Setting
{
    #[Id(generated: false)]
    #[Column('setting_key')]
    public string $key;

    #[Column]
    public string $value;
}
