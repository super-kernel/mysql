<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use PDO;
use PDOException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Exception\MysqlConnectionException;

use function hrtime;
use function is_array;

/**
 * Identifies the server thread that serves a connection, so that another connection can end it.
 *
 * @internal
 */
final readonly class ServerThread
{
    /**
     * @param int    $id     The connection id, which the server gives to another client after a restart
     * @param string $server The server's UUID
     * @param int    $seen   The monotonic time, in nanoseconds, at which the server had reported the id
     */
    public function __construct(private int $id, private string $server, private int $seen)
    {
    }

    /**
     * End the thread and its statement over a connection of its own. After a failover, behind a load balancer, or after
     * a restart, the id can belong to another client, so only the server that reported it, up ever since, is asked to.
     *
     * @throws MysqlConnectionException When the connection cannot be established
     * @throws PDOException             When the server refuses, or does not answer within the connect timeout
     */
    public function kill(MysqlConfig $option): void
    {
        $pdo = PdoConnector::connect($option);
        $deadline = new Deadline($option->connectTimeout);

        try {
            $age = (hrtime(true) - $this->seen) / 1_000_000_000;
            $statement = $pdo->query(
                'SELECT @@server_uuid, VARIABLE_VALUE FROM performance_schema.global_status'
                . " WHERE VARIABLE_NAME = 'Uptime'",
            );
            $status = false === $statement ? false : $statement->fetch(PDO::FETCH_NUM);

            // The uptime counts whole seconds, so it can lag behind by one.
            if (is_array($status) && $this->server === $status[0] && (int) $status[1] + 1 >= $age) {
                $pdo->exec('KILL ' . $this->id);
            }
        } finally {
            $deadline->settle();
        }
    }
}
