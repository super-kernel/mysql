<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Entity;

use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

/** Marks an id as generated although its table fills it with a column default instead of AUTO_INCREMENT. */
#[Table('tokens')]
final class Token
{
    #[Id]
    #[Column]
    public ?string $id = null;

    #[Column]
    public string $label;
}
