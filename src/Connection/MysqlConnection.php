<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use Pdo\Mysql;
use PDOException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Pool\Contract\ConnectionInterface;

/** A pooled MySQL connection whose PDO handle opens on first borrowing and closes with the connection. */
final class MysqlConnection implements ConnectionInterface
{
    private ?Mysql $pdo = null;

    public function __construct(private readonly MysqlConfig $option)
    {
    }

    /** @throws MysqlConnectionException When the socket hook is off in a coroutine, or connecting or setup fails */
    public function connect(): void
    {
        $this->pdo ??= PdoConnector::connect($this->option);
    }

    /**
     * Return the PDO handle for the current exclusive borrower.
     *
     * @throws MysqlConnectionException When no established connection is available
     */
    public function pdo(): Mysql
    {
        return $this->pdo ?? throw new MysqlConnectionException('The MySQL connection is not established.');
    }

    public function isHealthy(): bool
    {
        if (null === $this->pdo) {
            return false;
        }

        try {
            $statement = $this->pdo->query('SELECT 1');

            return false !== $statement && 1 === (int) $statement->fetchColumn();
        } catch (PDOException) {
            return false;
        }
    }

    /** @throws MysqlConnectionException When the replacement connection cannot be established */
    public function reconnect(): void
    {
        $this->pdo = null;
        $this->pdo = PdoConnector::connect($this->option);
    }

    /** Dropping the only handle closes the connection, which also rolls back an unfinished transaction. */
    public function close(): void
    {
        $this->pdo = null;
    }
}
