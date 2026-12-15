<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Entity;

use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('archived_notes', connection: 'archive')]
final class ArchivedNote
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $text;
}
