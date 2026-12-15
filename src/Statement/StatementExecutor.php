<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Statement;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Session\MysqlSession;

use function array_is_list;
use function get_debug_type;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;

/**
 * Prepares and executes one statement on a session's connection with typed bindings.
 *
 * @internal
 */
final class StatementExecutor
{
    /**
     * @param array<array-key, mixed> $bindings A list for ? placeholders or a map for :name placeholders
     *
     * @throws InvalidArgumentException When the bindings mix positional and named keys or hold an unsupported value
     * @throws LogicException           When the session has already finished
     * @throws MysqlConnectionException When the connection is not established
     * @throws MysqlQueryException      When preparing or executing the statement fails
     */
    public static function execute(MysqlSession $session, string $sql, array $bindings): PDOStatement
    {
        $pdo = $session->pdo();
        $positional = array_is_list($bindings);

        try {
            $statement = $pdo->prepare($sql);

            foreach ($bindings as $key => $value) {
                if ($positional === is_string($key)) {
                    throw new InvalidArgumentException(
                        'MySQL bindings must be a list for ? placeholders or a map for :name placeholders.',
                    );
                }

                $parameter = is_int($key) ? $key + 1 : $key;

                match (true) {
                    null === $value                     => $statement->bindValue($parameter, null, PDO::PARAM_NULL),
                    is_bool($value)                     => $statement->bindValue($parameter, (int) $value, PDO::PARAM_INT),
                    is_int($value)                      => $statement->bindValue($parameter, $value, PDO::PARAM_INT),
                    is_float($value)                    => $statement->bindValue($parameter, (string) $value),
                    is_string($value)                   => $statement->bindValue($parameter, $value),
                    $value instanceof DateTimeInterface => $statement->bindValue(
                        $parameter,
                        $value->format('000000' === $value->format('u') ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u'),
                    ),
                    $value instanceof BackedEnum        => $statement->bindValue(
                        $parameter,
                        $value->value,
                        is_int($value->value) ? PDO::PARAM_INT : PDO::PARAM_STR,
                    ),
                    default                             => throw new InvalidArgumentException(sprintf(
                        'A MySQL binding must be null, a scalar, a DateTimeInterface, or a BackedEnum; %s was given.',
                        get_debug_type($value),
                    )),
                };
            }

            $statement->execute();
        } catch (PDOException $exception) {
            throw QueryFailure::from($session, $exception);
        }

        return $statement;
    }
}
