<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Session;

use LogicException;
use Pdo\Mysql;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Pool\Contract\PoolInterface;
use Throwable;

/**
 * Owns one exclusive MySQL connection until its coroutine finishes, then returns it for reuse or discards it.
 *
 * @internal
 */
final class MysqlSession
{
    private bool $closed = false;

    private bool $reusable = true;

    /** @param PoolInterface<MysqlConnection> $pool */
    public function __construct(private readonly MysqlConnection $connection, private readonly PoolInterface $pool)
    {
    }

    /**
     * @throws LogicException           When this coroutine's session has already finished
     * @throws MysqlConnectionException When the connection is not established
     */
    public function pdo(): Mysql
    {
        if ($this->closed) {
            throw new LogicException('The MySQL session has already finished.');
        }

        return $this->connection->pdo();
    }

    /** Keep the connection from being reused, after its link broke or native access changed what it holds. */
    public function retire(): void
    {
        $this->reusable = false;
    }

    /**
     * Return a clean connection to the pool; discard a retired one, or one whose transaction is still open, which
     * closing rolls back.
     *
     * @throws Throwable When returning or discarding the connection fails
     */
    public function finish(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $reusable = $this->reusable;

        if ($reusable) {
            try {
                $reusable = !$this->connection->pdo()->inTransaction();
            } catch (MysqlConnectionException) {
                $reusable = false;
            }
        }

        if ($reusable) {
            $this->pool->release($this->connection);

            return;
        }

        $this->pool->discard($this->connection);
    }
}
