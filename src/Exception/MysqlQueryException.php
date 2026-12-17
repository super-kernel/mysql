<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Exception;

use Throwable;

/** Reports a failed statement or transaction command with the SQLSTATE and MySQL error code of its cause. */
final class MysqlQueryException extends MysqlException
{
    /**
     * @param string   $sqlState   The five-character SQLSTATE, such as 23000 for a constraint violation, HYT00 for a
     *                             statement that took longer than its timeout, or the general HY000 when the failure
     *                             reports none
     * @param int|null $driverCode The MySQL error number, such as 1062 for a duplicate key, when the driver reports one
     */
    public function __construct(
        string                 $message,
        public readonly string $sqlState,
        public readonly ?int   $driverCode,
        ?Throwable             $previous = null,
    )
    {
        parent::__construct($message, 0, $previous);
    }
}
