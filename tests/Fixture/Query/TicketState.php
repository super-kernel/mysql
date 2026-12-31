<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture\Query;

enum TicketState: string
{
    case Open = 'open';
    case Closed = 'closed';
}
