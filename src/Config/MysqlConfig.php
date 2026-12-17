<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Config;

use SensitiveParameter;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Pool\Config\PoolOption;

/** Connection settings and pool collaborators retained as one Config-owned item without connection I/O. */
final readonly class MysqlConfig
{
    /**
     * @param PoolOption<MysqlConnection> $poolOption       Pool behavior and collaborators for this item
     * @param string|null                 $database         The default schema, or null to connect without one
     * @param string|null                 $password         Kept out of stack traces
     * @param string|null                 $collation        The collation applied with the charset after connecting;
     *                                                      null keeps the charset's default
     * @param string|null                 $timezone         The session time zone, an offset such as +00:00 or a zone
     *                                                      name such as UTC, in which dates are also exchanged; null
     *                                                      keeps the server's and exchanges dates in PHP's default
     *                                                      zone
     * @param int                         $connectTimeout   Whole seconds that establishing a connection may take, from
     *                                                      the TCP connection through the server's handshake to the
     *                                                      session settings
     * @param float|null                  $statementTimeout Seconds, at least 0.001, that a statement or a transaction
     *                                                      command may take before it is ended and its connection
     *                                                      closed; null sets no limit
     */
    public function __construct(
        public PoolOption $poolOption,
        public string     $host = '127.0.0.1',
        public int        $port = 3306,
        public ?string    $database = null,
        public string     $username = 'root',
        #[SensitiveParameter]
        public ?string    $password = null,
        public string     $charset = 'utf8mb4',
        public ?string    $collation = null,
        public ?string    $timezone = null,
        public int        $connectTimeout = 1,
        public ?float     $statementTimeout = null,
    )
    {
    }
}
