<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Entity;

use DateTimeImmutable;
use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

#[Table('members')]
final class Member
{
    #[Id]
    #[Column]
    public readonly int $id;

    #[Column]
    public string $name;

    #[Column('score')]
    public ?float $points = null;

    #[Column]
    public bool $admin = false;

    #[Column('joined_at')]
    public DateTimeImmutable $joinedAt;

    #[Column]
    public MemberStatus $status = MemberStatus::Active;

    #[Column]
    public MemberLevel $level = MemberLevel::Basic;

    /** @var array<array-key, mixed> */
    #[Column]
    public array $tags = [];

    public string $unmapped = 'kept';
}
