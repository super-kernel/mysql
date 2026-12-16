<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Session;

use DateTimeZone;
use LogicException;
use Pdo\Mysql;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Pool\Contract\PoolInterface;
use Swoole\Coroutine;
use Throwable;

/**
 * Owns one exclusive MySQL connection and its transaction state until its coroutine finishes, then returns the
 * connection for reuse or discards it.
 *
 * @internal
 */
final class MysqlSession
{
    private bool $closed = false;

    private bool $reusable = true;

    private int $transactionLevel = 0;

    private bool $transactionLost = false;

    private readonly int $owner;

    /**
     * @param PoolInterface<MysqlConnection> $pool
     * @param DateTimeZone                   $timeZone The zone in which dates are exchanged with MySQL
     */
    public function __construct(
        private readonly MysqlConnection $connection,
        private readonly PoolInterface   $pool,
        public readonly DateTimeZone     $timeZone,
    )
    {
        $this->owner = Coroutine::getCid();
    }

    /**
     * @throws LogicException           When the session has finished, or another coroutine uses it
     * @throws MysqlConnectionException When the connection is not established
     */
    public function pdo(): Mysql
    {
        if ($this->closed) {
            throw new LogicException('The MySQL session has already finished.');
        }

        // One connection cannot serve two coroutines: their statements and transactions would interleave.
        if (Coroutine::getCid() !== $this->owner) {
            throw new LogicException(
                'The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.',
            );
        }

        return $this->connection->pdo();
    }

    /** Keep the connection from being reused, after its link broke or native access changed what it holds. */
    public function retire(): void
    {
        $this->reusable = false;
    }

    /** @return int The number of transactions and savepoints that are open */
    public function transactionLevel(): int
    {
        return $this->transactionLevel;
    }

    public function enterTransaction(): void
    {
        ++$this->transactionLevel;
    }

    /** Close the innermost transaction or savepoint; closing the outermost one also clears a lost transaction. */
    public function leaveTransaction(): void
    {
        if (0 < $this->transactionLevel) {
            --$this->transactionLevel;
        }

        if (0 === $this->transactionLevel) {
            $this->transactionLost = false;
        }
    }

    /** Record that the server ended the open transaction, such as on a deadlock, while its scopes are still open. */
    public function loseTransaction(): void
    {
        if (0 < $this->transactionLevel) {
            $this->transactionLost = true;
        }
    }

    public function transactionLost(): bool
    {
        return $this->transactionLost;
    }

    /**
     * Refuse work in a transaction that the server ended, so that its statements cannot commit one by one.
     *
     * @throws MysqlQueryException When the server ended the open transaction
     */
    public function assertTransactionIntact(): void
    {
        if ($this->transactionLost) {
            throw new MysqlQueryException(
                'The MySQL server ended the transaction, such as on a deadlock or an implicit commit; roll it back to'
                . ' where it began before running statements.',
                '25000',
                null,
            );
        }
    }

    /**
     * Return a clean connection to the pool; discard a retired one, or one with a transaction still open, which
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
        $reusable = $this->reusable && 0 === $this->transactionLevel;

        if ($reusable) {
            try {
                $reusable = !$this->connection->pdo()->inTransaction();
            } catch (Throwable) {
                // A connection whose state cannot be read is not known to be clean.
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
