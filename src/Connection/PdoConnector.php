<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use PDO;
use Pdo\Mysql;
use PDOException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionValidator;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;
use SuperKernel\Mysql\Exception\MysqlConnectionException;

use function is_array;
use function is_int;
use function sprintf;

/**
 * Opens a configured PDO MySQL connection, refusing to block a coroutine's thread without Swoole's socket hook.
 *
 * @internal
 */
final class PdoConnector
{
    /**
     * @throws InvalidMysqlConfigurationException When the settings are invalid
     * @throws MysqlConnectionException           When the socket hook is off in a coroutine, or connecting or setup
     *                                            fails or, in a coroutine, takes longer than the connect timeout
     */
    public static function connect(MysqlConfig $option): Mysql
    {
        // The settings reach the DSN and the SET statements, so every path to a connection checks them.
        MysqlOptionValidator::validate($option);
        SocketHook::assertEnabled($option);

        $dsn = 'mysql:host=' . $option->host . ';port=' . $option->port
            . (null === $option->database ? '' : ';dbname=' . $option->database)
            . ';charset=' . $option->charset;
        $deadline = new Deadline($option->connectTimeout);

        try {
            $pdo = new Mysql($dsn, $option->username, $option->password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // One second beyond the deadline, so that the deadline ends a slow setup in every phase.
                PDO::ATTR_TIMEOUT            => $option->connectTimeout + (int) $deadline->armed(),
                Mysql::ATTR_MULTI_STATEMENTS => false,
            ]);

            if (null !== $option->collation) {
                $pdo->exec("SET NAMES '" . $option->charset . "' COLLATE '" . $option->collation . "'");
            }

            if (null !== $option->timezone) {
                $pdo->exec("SET time_zone = '" . $option->timezone . "'");
            }
        } catch (PDOException $exception) {
            // The driver's message can name the user and the client's address, so only its cause carries it.
            $information = $exception->errorInfo;
            $driverCode = is_array($information) && is_int($information[1] ?? null) ? $information[1] : null;

            throw new MysqlConnectionException(
                match (true) {
                    $deadline->expired() => sprintf(
                        'Connecting to MySQL took longer than its connect timeout of %d s.',
                        $option->connectTimeout,
                    ),
                    null === $driverCode => 'Connecting to MySQL failed.',
                    default              => sprintf('Connecting to MySQL failed with MySQL error %d.', $driverCode),
                },
                0,
                $exception,
            );
        } finally {
            $deadline->settle();
        }

        return $pdo;
    }
}
