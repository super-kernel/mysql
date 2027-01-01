<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Session;

use DateTimeZone;
use LogicException;
use Pdo\Mysql;
use PDOException;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Exception\TransactionCallbackException;
use SuperKernel\Mysql\Testing\RollbackScope;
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

    /** The rollback scope that holds the outermost transaction level, or null when none is open */
    private ?RollbackScope $rollbackScope = null;

    private readonly int $owner;

    /** The callbacks that the open transaction levels run when they commit or roll back */
    public readonly TransactionCallbacks $callbacks;

    /**
     * @param PoolInterface<MysqlConnection> $pool
     * @param DateTimeZone                   $timeZone         The zone in which dates are exchanged with MySQL
     * @param float|null                     $statementTimeout Seconds that a statement may take unless it has its own
     *                                                         timeout; null sets no limit
     */
    public function __construct(
        private readonly MysqlConnection $connection,
        private readonly PoolInterface   $pool,
        public readonly DateTimeZone     $timeZone,
        public readonly ?float           $statementTimeout = null,
    )
    {
        $this->owner = Coroutine::getCid();
        $this->callbacks = new TransactionCallbacks();
    }

    /** @throws LogicException When the session has finished, or another coroutine uses it */
    public function assertOwned(): void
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
    }

    /**
     * @throws LogicException           When the session has finished, or another coroutine uses it
     * @throws MysqlConnectionException When the connection is not established, or a timeout closed it
     */
    public function pdo(): Mysql
    {
        $this->assertOwned();

        return $this->connection->pdo();
    }

    /**
     * Prepare for abort(), which can end a statement at the server only when the server thread is known before.
     *
     * @throws MysqlConnectionException When the connection is not established, or a timeout closed it
     * @throws PDOException             When the server does not answer
     */
    public function identify(): void
    {
        $this->connection->identify();
    }

    /** Give the connection up during a statement: close it, end the statement at the server, lose the transaction. */
    public function abort(): void
    {
        $this->retire();
        $this->loseTransaction();
        $this->connection->abort();
    }

    /** Whether abort() closed the connection, which rolls back its transaction. */
    public function aborted(): bool
    {
        return $this->connection->aborted();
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

    /** @return int The transaction levels that a rollback scope holds beneath the ones that code opens: 0 or 1 */
    public function baseLevel(): int
    {
        return null === $this->rollbackScope ? 0 : 1;
    }

    public function rollbackScope(): ?RollbackScope
    {
        return $this->rollbackScope;
    }

    /** Record the rollback scope that holds the outermost transaction level, or null once it rolled back. */
    public function setRollbackScope(?RollbackScope $scope): void
    {
        $this->rollbackScope = $scope;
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
     * closing rolls back, and then run the afterRollBack callbacks of the transaction, innermost level first.
     *
     * @throws TransactionCallbackException When an afterRollBack callback fails, with every failure
     * @throws Throwable                    When returning or discarding the connection fails, which takes precedence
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

        try {
            $this->pool->discard($this->connection);
        } finally {
            // Closing the connection rolled back a transaction left open, so its rollback callbacks run, also when the
            // connection could not be discarded cleanly.
            $failures = TransactionCallbacks::invoke($this->callbacks->abandon());
        }

        if ([] !== $failures) {
            throw new TransactionCallbackException(false, $failures);
        }
    }
}
