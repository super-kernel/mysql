<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Statement;

use PDOException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Session\MysqlSession;

use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function str_starts_with;

/**
 * Turns a PDO failure into a query exception, retiring the session when the failure lost the connection and marking
 * its transaction lost when the server rolled it back.
 *
 * @internal
 */
final class QueryFailure
{
    /** MySQL error numbers that leave the connection unusable, such as 2006 for a server that has gone away */
    private const array LOST_CONNECTION_CODES = [
        1053,
        2002,
        2003,
        2006,
        2013,
        2055,
        4031,
    ];

    public static function from(MysqlSession $session, PDOException $exception): MysqlQueryException
    {
        $information = $exception->errorInfo;
        $code = $exception->getCode();
        // PDO itself reports some failures, such as a commit without a transaction, without a SQLSTATE.
        $sqlState = match (true) {
            is_array($information) && is_string($information[0] ?? null) => $information[0],
            is_string($code) && '' !== $code                             => $code,
            default                                                      => 'HY000',
        };
        $driverCode = is_array($information) && is_int($information[1] ?? null) ? $information[1] : null;

        // SQLSTATE class 08 reports connection exceptions.
        if (str_starts_with($sqlState, '08') || in_array($driverCode, self::LOST_CONNECTION_CODES, true)) {
            $session->retire();
        }

        // A deadlock rolls back the whole transaction, its savepoints included.
        if ('40001' === $sqlState || 1213 === $driverCode) {
            $session->loseTransaction();
        }

        return new MysqlQueryException($exception->getMessage(), $sqlState, $driverCode, $exception);
    }
}
