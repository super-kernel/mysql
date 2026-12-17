<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Statement;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDOException;
use SuperKernel\Mysql\Connection\Deadline;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Session\MysqlSession;

use function is_finite;
use function sprintf;

/**
 * Runs one statement or transaction command within its timeout and reports its failure as a query exception.
 *
 * @internal
 */
final class BoundedCommand
{
    /**
     * @template T
     *
     * @param float|null   $timeout Seconds that the command may take; null applies the session's timeout
     * @param Closure(): T $command Takes the PDO handle from the session itself: a handle that it captured would reach
     *                              the trace of its exception and keep the aborted connection open
     *
     * @return T
     *
     * @throws InvalidArgumentException When the timeout is invalid, or the command refuses its input
     * @throws LogicException           When the session has finished, or another coroutine uses it
     * @throws MysqlConnectionException When the connection is not established
     * @throws MysqlQueryException      When the command fails or takes longer than its timeout
     */
    public static function run(MysqlSession $session, ?float $timeout, Closure $command): mixed
    {
        $timeout ??= $session->statementTimeout;

        if (null !== $timeout && (!is_finite($timeout) || 0.001 > $timeout)) {
            throw new InvalidArgumentException(
                'A MySQL statement timeout must be a finite number of seconds and at least 0.001.',
            );
        }

        $deadline = new Deadline($timeout);

        try {
            if (null !== $timeout) {
                $session->identify();
            }

            return $command();
        } catch (PDOException $exception) {
            if (!$deadline->expired()) {
                throw QueryFailure::from($session, $exception);
            }

            // The server's answer may still arrive, and the next statement would read it as its own.
            $session->abort();

            throw new MysqlQueryException(
                sprintf('A MySQL statement took longer than its timeout of %s s; its connection is closed.', $timeout),
                'HYT00',
                null,
                $exception,
            );
        } finally {
            $deadline->settle();
        }
    }
}
