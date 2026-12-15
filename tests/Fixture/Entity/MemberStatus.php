<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Entity;

enum MemberStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}
