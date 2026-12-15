<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Pool;

use SuperKernel\Pool\Exception\PoolException;

/**
 * Rejects MySQL pool use outside the process and thread that created the pool.
 *
 * @internal
 */
final class OwnerGuard
{
    /** @throws PoolException When a pool is used outside its owning process or thread */
    public static function assert(string $owner): void
    {
        if ($owner !== OwnerIdentity::current()) {
            throw new PoolException('A MySQL pool cannot be shared between processes or threads.');
        }
    }
}
