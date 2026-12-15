<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Pool;

use SuperKernel\Mysql\Database;
use Swoole\Coroutine\Context;
use WeakMap;

/**
 * Keeps the databases of every MySQL pool in the current coroutine context.
 *
 * @internal
 */
final class CoroutineSessions
{
    /** @return WeakMap<MysqlPool, array<int, Database>> Each pool's databases, keyed by their pool option */
    public static function of(Context $context): WeakMap
    {
        $sessions = $context[MysqlPool::class] ?? null;

        if (!$sessions instanceof WeakMap) {
            $sessions = new WeakMap();
            $context[MysqlPool::class] = $sessions;
        }

        return $sessions;
    }
}
