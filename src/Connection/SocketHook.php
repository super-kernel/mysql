<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use Swoole\Coroutine;
use Swoole\Runtime;

use function strtolower;

use const SWOOLE_HOOK_TCP;
use const SWOOLE_HOOK_UNIX;

/**
 * Refuses MySQL I/O in a coroutine that lacks the Swoole socket hook of its host, which would block its thread.
 *
 * @internal
 */
final class SocketHook
{
    /** @throws MysqlConnectionException When the current coroutine lacks the socket hook of the item's host */
    public static function assertEnabled(MysqlConfig $option): void
    {
        // mysqlnd reaches localhost through a Unix socket and every other host through TCP.
        $hook = 'localhost' === strtolower($option->host) ? SWOOLE_HOOK_UNIX : SWOOLE_HOOK_TCP;

        if (0 < Coroutine::getCid() && 0 === (Runtime::getHookFlags() & $hook)) {
            throw new MysqlConnectionException(
                'A coroutine can use MySQL only with Swoole\'s socket hooks, or each query blocks its thread; enable'
                . ' them with the server setting hook_flags or Swoole\Runtime::enableCoroutine(), such as'
                . ' SWOOLE_HOOK_ALL.',
            );
        }
    }
}
