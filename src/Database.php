<?php

declare(strict_types=1);

namespace SuperKernel\Mysql;

use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;
use Pdo\Mysql;
use PDOException;
use PDOStatement;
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
 * DateTimeInterface, which MySQL receives as its date and time in the zone that timeZone() returns, or a BackedEnum,
 * which it receives as its value. A bool goes as 1 or 0, and a float, which must be finite, as an exact binary DOUBLE.
 * Rows are arrays keyed by column name, holding what MySQL returns: integers as int, FLOAT and DOUBLE as float,
 * DECIMAL, date, time, and JSON columns as strings.
 *
 * When the server ends an open transaction itself, as on a deadlock or with a statement that commits implicitly, the
 * statements, savepoints, and commits of that transaction raise a MysqlQueryException with SQLSTATE 25000 until it is
 * rolled back to where it began, so that none of them runs outside it.
 */
final readonly class Database
{
    /** @internal MysqlFactory::get() provides the database of the current coroutine. */
    public function __construct(private MysqlSession $session)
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
        return StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            static fn(PDOStatement $statement): array => $statement->fetchAll(PDO::FETCH_ASSOC),
        );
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
        $row = StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            static fn(PDOStatement $statement): array|false => $statement->fetch(PDO::FETCH_ASSOC),
        );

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
        $value = StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            static fn(PDOStatement $statement): mixed => $statement->fetchColumn(),
        );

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
        return StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            static fn(PDOStatement $statement): int => $statement->rowCount(),
        );
    }

    /** @return string The AUTO_INCREMENT value that the latest statement generated, or 0 when it generated none */
    public function lastInsertId(): string
    {
        return (string) $this->session->pdo()->lastInsertId();
    }

    /** @return DateTimeZone The zone of the dates exchanged with MySQL: the item's time zone, or PHP's default zone */
    public function timeZone(): DateTimeZone
    {
        return $this->session->timeZone;
    }

    /**
     * Begin a transaction, or set a savepoint inside the active one.
     *
     * @throws MysqlQueryException When MySQL refuses the transaction or savepoint, or the server ended the transaction
     */
    public function beginTransaction(): void
    {
        $level = $this->session->transactionLevel();
        $pdo = $this->session->pdo();
        $this->session->assertTransactionIntact();

        try {
            if (0 === $level) {
                $pdo->beginTransaction();
            } else {
                $pdo->exec('SAVEPOINT superkernel_' . $level);
            }
        } catch (PDOException $exception) {
            throw QueryFailure::from($this->session, $exception);
        }

        $this->session->enterTransaction();
    }

    /**
     * Commit the transaction, or release the innermost savepoint.
     *
     * @throws LogicException      When no transaction is active
     * @throws MysqlQueryException When MySQL refuses the commit, or the server ended the transaction, which then stays
     *                             open here until it is rolled back
     */
    public function commit(): void
    {
        $level = $this->session->transactionLevel();

        if (0 === $level) {
            throw new LogicException('No MySQL transaction is active.');
        }

        $pdo = $this->session->pdo();
        $this->session->assertTransactionIntact();

        try {
            if (1 === $level) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT superkernel_' . ($level - 1));
            }
        } catch (PDOException $exception) {
            throw QueryFailure::from($this->session, $exception);
        }

        $this->session->leaveTransaction();
    }

    /**
     * Roll back the transaction, or roll back to the innermost savepoint. The level drops even when this fails, and a
     * failed rollback to a savepoint leaves the rest of the transaction unable to run statements until it is rolled
     * back to where it began.
     *
     * @throws LogicException      When no transaction is active
     * @throws MysqlQueryException When MySQL refuses the rollback
     */
    public function rollBack(): void
    {
        $level = $this->session->transactionLevel();

        if (0 === $level) {
            throw new LogicException('No MySQL transaction is active.');
        }

        try {
            $pdo = $this->session->pdo();

            // Once the server ended the transaction, its savepoints are gone and nothing is left to roll back.
            if (1 === $level && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (1 < $level && !$this->session->transactionLost()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT superkernel_' . ($level - 1));
            }
        } catch (PDOException $exception) {
            $this->session->loseTransaction();

            throw QueryFailure::from($this->session, $exception);
        } finally {
            $this->session->leaveTransaction();
        }
    }

    /**
     * Run the callback in a transaction, or in a savepoint when one is active: commit when it returns, roll back
     * when it throws, and rethrow its failure. The callback must end exactly the transactions it begins.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T The callback's result
     *
     * @throws LogicException When the callback ended a transaction it did not begin or left one open
     * @throws Throwable      When the callback, the commit, or beginning the transaction fails
     */
    public function transaction(callable $callback): mixed
    {
        $level = $this->session->transactionLevel();
        $this->beginTransaction();

        try {
            $result = $callback($this);

            if ($this->session->transactionLevel() !== $level + 1) {
                throw new LogicException(
                    'A transaction() callback must commit or roll back the transactions it begins, and no other.',
                );
            }

            $this->commit();

            return $result;
        } catch (Throwable $exception) {
            while ($this->session->transactionLevel() > $level) {
                try {
                    $this->rollBack();
                } catch (Throwable) {
                    // The failure that ended the transaction is the one to report; rollBack() closed its scope anyway.
                }
            }

            throw $exception;
        }
    }

    public function inTransaction(): bool
    {
        return 0 < $this->session->transactionLevel();
    }

    /** @return int The number of transactions and savepoints that are open */
    public function transactionLevel(): int
    {
        return $this->session->transactionLevel();
    }

    /**
     * Return the native PDO handle. Whatever it changes stays with the connection, so the connection is discarded
     * instead of reused when the coroutine ends. Do not keep the handle beyond the coroutine.
     *
     * @throws LogicException           When the coroutine has ended, or another coroutine uses this database
     * @throws MysqlConnectionException When the connection is not established
     */
    public function pdo(): Mysql
    {
        $pdo = $this->session->pdo();
        $this->session->retire();

        return $pdo;
    }
}
