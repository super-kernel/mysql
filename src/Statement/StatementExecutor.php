<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Statement;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOStatement;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Session\MysqlSession;

use function array_is_list;
use function get_debug_type;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;

/**
 * Prepares and executes one statement on a session's connection with typed bindings, and reads its result, all within
 * the statement's timeout.
 *
 * @internal
 */
final class StatementExecutor
{
    /**
     * @template T
     *
     * @param array<array-key, mixed>  $bindings A list for ? placeholders or a map for :name placeholders
     * @param float|null               $timeout  Seconds that the statement may take; null applies the session's timeout
     * @param Closure(PDOStatement): T $result   Reads the result of the executed statement
     *
     * @return T
     *
     * @throws InvalidArgumentException When the timeout is invalid, or the bindings mix positional and named keys or
     *                                  hold an unsupported value, such as INF or NAN
     * @throws LogicException           When the session has finished, or another coroutine uses it
     * @throws MysqlConnectionException When the connection is not established, or a timeout closed it
     * @throws MysqlQueryException      When the statement fails, takes longer than its timeout, or runs in a transaction
     *                                  that the server ended
     */
    public static function execute(
        MysqlSession $session,
        string       $sql,
        array        $bindings,
        ?float       $timeout,
        Closure      $result,
    ): mixed
    {
        $session->assertOwned();
        $session->assertTransactionIntact();

        $value = BoundedCommand::run($session, $timeout, static function () use (
            $session,
            $sql,
            $bindings,
            $result,
        ): mixed {
            $statement = $session->pdo()->prepare($sql);
            $positional = array_is_list($bindings);

            foreach ($bindings as $key => $value) {
                if ($positional === is_string($key)) {
                    throw new InvalidArgumentException(
                        'MySQL bindings must be a list for ? placeholders or a map for :name placeholders.',
                    );
                }

                $bound = match (true) {
                    null === $value, is_int($value), is_string($value) => $value,
                    is_bool($value)                                    => (int) $value,
                    is_float($value)                                   => is_finite($value)
                        ? $value
                        : throw new InvalidArgumentException(
                            'A MySQL binding must be a finite float; MySQL stores no INF or NAN.',
                        ),
                    // A date goes as its wall-clock time in the session's zone, which reading uses too.
                    $value instanceof DateTimeInterface => DateTimeImmutable::createFromInterface($value)
                        ->setTimezone($session->timeZone)
                        ->format('000000' === $value->format('u') ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u'),
                    $value instanceof BackedEnum => $value->value,
                    default                      => throw new InvalidArgumentException(sprintf(
                        'A MySQL binding must be null, a scalar, a DateTimeInterface, or a BackedEnum; %s was given.',
                        get_debug_type($value),
                    )),
                };

                // PDO has no float type. With PARAM_INT a float keeps its type, and mysqlnd sends it as an exact
                // binary DOUBLE, while PARAM_STR would round it to the precision setting first.
                $statement->bindValue(is_int($key) ? $key + 1 : $key, $bound, match (true) {
                    null === $bound                  => PDO::PARAM_NULL,
                    is_int($bound), is_float($bound) => PDO::PARAM_INT,
                    default                          => PDO::PARAM_STR,
                });
            }

            $statement->execute();

            return $result($statement);
        });

        // A statement such as DDL commits the open transaction implicitly; its scopes then run nothing more.
        if (0 < $session->transactionLevel() && !$session->pdo()->inTransaction()) {
            $session->loseTransaction();
        }

        return $value;
    }
}
