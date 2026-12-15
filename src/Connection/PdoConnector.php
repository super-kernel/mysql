<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use PDO;
use Pdo\Mysql;
use PDOException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use Swoole\Coroutine;
use Swoole\Runtime;

use function strtolower;

use const SWOOLE_HOOK_TCP;
use const SWOOLE_HOOK_UNIX;

/**
 * Opens a configured PDO MySQL connection, refusing to block a coroutine's thread without Swoole's socket hook.
 *
 * @internal
 */
final class PdoConnector
{
    /** @throws MysqlConnectionException When the socket hook is off in a coroutine, or connecting or setup fails */
    public static function connect(MysqlConfig $option): Mysql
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

        $dsn = 'mysql:host=' . $option->host . ';port=' . $option->port
            . (null === $option->database ? '' : ';dbname=' . $option->database)
            . ';charset=' . $option->charset;

        try {
            $pdo = new Mysql($dsn, $option->username, $option->password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => $option->connectTimeout,
                Mysql::ATTR_MULTI_STATEMENTS => false,
            ]);

            if (null !== $option->collation) {
                $pdo->exec("SET NAMES '" . $option->charset . "' COLLATE '" . $option->collation . "'");
            }

            if (null !== $option->timezone) {
                $pdo->exec("SET time_zone = '" . $option->timezone . "'");
            }
        } catch (PDOException $exception) {
            throw new MysqlConnectionException(
                'Connecting to MySQL failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        return $pdo;
    }
}
