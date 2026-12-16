<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use Pdo\Mysql;
use PDOException;

/** A native connection whose transaction state cannot be read, created without connecting. */
final class UnreadableMysql extends Mysql
{
    public function inTransaction(): bool
    {
        throw new PDOException('The connection state cannot be read.');
    }
}
