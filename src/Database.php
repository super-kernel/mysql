<?php

declare(strict_types=1);

namespace SuperKernel\Mysql;

use InvalidArgumentException;
use LogicException;
use PDO;
use Pdo\Mysql;
use PDOException;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Mysql\Statement\QueryFailure;
use SuperKernel\Mysql\Statement\StatementExecutor;
use Throwable;

/**
 * The current coroutine's connection to one configured MySQL server, used with SQL and its bindings.
 *
 * Bindings are a list for ? placeholders or a map for :name placeholders. A binding is null, a scalar, a
 * DateTimeInterface, which MySQL receives as its date and time, or a BackedEnum, which it receives as its value. A
 * bool goes as 1 or 0, and a float, which must be finite, as its shortest exact decimal.
 * Rows are arrays keyed by column name, holding what MySQL returns: integers as int, FLOAT and DOUBLE as float,
 * DECIMAL, date, time, and JSON columns as strings.
 */
final class Database
{
    private int $transactionLevel = 0;

    /** @internal MysqlFactory::get() provides the database of the current coroutine. */
    public function __construct(private readonly MysqlSession $session)
    {
    }

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return list<array<string, mixed>> Every row of the result
     *
     * @throws InvalidArgumentException When a binding is not supported
     * @throws MysqlQueryException      When the statement fails
     */
    public function select(string $sql, array $bindings = []): array
    {
        return StatementExecutor::execute($this->session, $sql, $bindings)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return array<string, mixed>|null The first row of the result, or null when it has none
     *
     * @throws InvalidArgumentException When a binding is not supported
     * @throws MysqlQueryException      When the statement fails
     */
    public function selectOne(string $sql, array $bindings = []): ?array
    {
        $row = StatementExecutor::execute($this->session, $sql, $bindings)->fetch(PDO::FETCH_ASSOC);

        return false === $row ? null : $row;
    }

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return mixed The first column of the first row, or null when the result has no row
     *
     * @throws InvalidArgumentException When a binding is not supported
     * @throws MysqlQueryException      When the statement fails
     */
    public function scalar(string $sql, array $bindings = []): mixed
    {
        $value = StatementExecutor::execute($this->session, $sql, $bindings)->fetchColumn();

        return false === $value ? null : $value;
    }

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return int The number of rows that the statement changed
     *
     * @throws InvalidArgumentException When a binding is not supported
     * @throws MysqlQueryException      When the statement fails
     */
    public function execute(string $sql, array $bindings = []): int
    {
        return StatementExecutor::execute($this->session, $sql, $bindings)->rowCount();
    }

    /** @return string The AUTO_INCREMENT value that this connection's last insert generated, or 0 */
    public function lastInsertId(): string
    {
        return (string) $this->session->pdo()->lastInsertId();
    }

    /**
     * Begin a transaction, or set a savepoint inside the active one.
     *
     * @throws MysqlQueryException When MySQL refuses the transaction or savepoint
     */
    public function beginTransaction(): void
    {
        $pdo = $this->session->pdo();

        try {
            if (0 === $this->transactionLevel) {
                $pdo->beginTransaction();
            } else {
                $pdo->exec('SAVEPOINT superkernel_' . $this->transactionLevel);
            }
        } catch (PDOException $exception) {
            throw QueryFailure::from($this->session, $exception);
        }

        ++$this->transactionLevel;
    }

    /**
     * Commit the transaction, or release the innermost savepoint.
     *
     * @throws LogicException      When no transaction is active
     * @throws MysqlQueryException When MySQL refuses the commit
     */
    public function commit(): void
    {
        if (0 === $this->transactionLevel) {
            throw new LogicException('No MySQL transaction is active.');
        }

        $pdo = $this->session->pdo();

        try {
            if (1 === $this->transactionLevel) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT superkernel_' . ($this->transactionLevel - 1));
            }
        } catch (PDOException $exception) {
            throw QueryFailure::from($this->session, $exception);
        }

        --$this->transactionLevel;
    }

    /**
     * Roll back the transaction, or roll back to the innermost savepoint. The level drops even when this fails.
     *
     * @throws LogicException      When no transaction is active
     * @throws MysqlQueryException When MySQL refuses the rollback
     */
    public function rollBack(): void
    {
        if (0 === $this->transactionLevel) {
            throw new LogicException('No MySQL transaction is active.');
        }

        try {
            $pdo = $this->session->pdo();

            if (1 === $this->transactionLevel) {
                $pdo->rollBack();
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT superkernel_' . ($this->transactionLevel - 1));
            }
        } catch (PDOException $exception) {
            throw QueryFailure::from($this->session, $exception);
        } finally {
            --$this->transactionLevel;
        }
    }

    /**
     * Run the callback in a transaction, or in a savepoint when one is active: commit when it returns, roll back
     * when it throws, and rethrow its failure.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T The callback's result
     *
     * @throws Throwable When the callback, the commit, or beginning the transaction fails
     */
    public function transaction(callable $callback): mixed
    {
        $level = $this->transactionLevel;
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($this->transactionLevel > $level) {
                try {
                    $this->rollBack();
                } catch (Throwable) {
                    // The failure that ended the transaction is the one to report; a lost connection is retired.
                }
            }

            throw $exception;
        }
    }

    public function inTransaction(): bool
    {
        return 0 < $this->transactionLevel;
    }

    /** @return int The number of transactions and savepoints that are open */
    public function transactionLevel(): int
    {
        return $this->transactionLevel;
    }

    /**
     * Return the native PDO handle. Whatever it changes stays with the connection, so the connection is discarded
     * instead of reused when the coroutine ends. Do not keep the handle beyond the coroutine.
     *
     * @throws MysqlConnectionException When the connection is not established
     */
    public function pdo(): Mysql
    {
        $this->session->retire();

        return $this->session->pdo();
    }
}
