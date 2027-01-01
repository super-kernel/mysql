<?php

declare(strict_types=1);

namespace SuperKernel\Mysql;

use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;
use Pdo\Mysql;
use PDOStatement;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Exception\TransactionCallbackException;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Mysql\Session\TransactionCallbacks;
use SuperKernel\Mysql\Statement\BoundedCommand;
use SuperKernel\Mysql\Statement\StatementExecutor;
use SuperKernel\Mysql\Testing\RollbackScope;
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
 *
 * With a statement timeout, from the item's statementTimeout or a statement's own timeout argument, a statement that
 * takes longer raises a MysqlQueryException with SQLSTATE HYT00. The item's timeout also covers beginning, committing,
 * and rolling back. The connection is then closed, which rolls back its transaction, and the server is asked to end the
 * statement; without a transaction, or on a commit, it can still have taken effect. Only another coroutine gets a new
 * connection.
 *
 * Inside a RollbackScope the database behaves as outside one, except that nothing it runs reaches the server for good:
 * its transactions are savepoints of the scope's transaction, whose levels inTransaction() and transactionLevel() leave
 * out, and the scope rolls everything back.
 */
final readonly class Database
{
    /** @internal MysqlFactory::get() provides the database of the current coroutine. */
    public function __construct(private MysqlSession $session)
    {
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @param float|null              $timeout  Seconds that this statement may take instead of the item's timeout
     *
     * @return list<array<string, mixed>> Every row of the result
     *
     * @throws InvalidArgumentException When a binding or the timeout is not supported
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function select(string $sql, array $bindings = [], ?float $timeout = null): array
    {
        return StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            $timeout,
            static fn(PDOStatement $statement): array => $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @param float|null              $timeout  Seconds that this statement may take instead of the item's timeout
     *
     * @return array<string, mixed>|null The first row of the result, or null when it has none
     *
     * @throws InvalidArgumentException When a binding or the timeout is not supported
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function selectOne(string $sql, array $bindings = [], ?float $timeout = null): ?array
    {
        $row = StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            $timeout,
            static fn(PDOStatement $statement): array|false => $statement->fetch(PDO::FETCH_ASSOC),
        );

        return false === $row ? null : $row;
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @param float|null              $timeout  Seconds that this statement may take instead of the item's timeout
     *
     * @return mixed The first column of the first row, or null when the result has no row
     *
     * @throws InvalidArgumentException When a binding or the timeout is not supported
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function scalar(string $sql, array $bindings = [], ?float $timeout = null): mixed
    {
        $value = StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            $timeout,
            static fn(PDOStatement $statement): mixed => $statement->fetchColumn(),
        );

        return false === $value ? null : $value;
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @param float|null              $timeout  Seconds that this statement may take instead of the item's timeout
     *
     * @return int The number of rows that the statement changed
     *
     * @throws InvalidArgumentException When a binding or the timeout is not supported
     * @throws MysqlQueryException      When the statement fails or takes longer than its timeout
     */
    public function execute(string $sql, array $bindings = [], ?float $timeout = null): int
    {
        return StatementExecutor::execute(
            $this->session,
            $sql,
            $bindings,
            $timeout,
            static fn(PDOStatement $statement): int => $statement->rowCount(),
        );
    }

    /**
     * Start a query on a table of this database: a table or schema.table, optionally with AS alias, or with the alias
     * given. The query runs here, in this coroutine and its transaction.
     *
     * @throws InvalidArgumentException When the table or the alias is not accepted
     */
    public function table(string $table, ?string $alias = null): QueryBuilder
    {
        return new QueryBuilder($this)->from($table, $alias);
    }

    /** Start a query on this database without a table, for fromSub() or a SELECT of expressions alone. */
    public function query(): QueryBuilder
    {
        return new QueryBuilder($this);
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
     * @throws MysqlQueryException When MySQL refuses the transaction or savepoint or takes longer than the item's
     *                             timeout, or the server ended the transaction
     */
    public function beginTransaction(): void
    {
        $session = $this->session;
        $level = $session->transactionLevel();
        $session->assertOwned();
        $session->assertTransactionIntact();

        BoundedCommand::run($session, null, static function () use ($session, $level): void {
            if (0 === $level) {
                $session->pdo()->beginTransaction();
            } else {
                $session->pdo()->exec('SAVEPOINT superkernel_' . $level);
            }
        });

        $session->enterTransaction();
    }

    /**
     * Commit the transaction, or release the innermost savepoint, whose afterCommit and afterRollBack callbacks then
     * belong to the enclosing level. Committing the outermost transaction runs its afterCommit callbacks.
     *
     * @throws LogicException               When no transaction is active
     * @throws MysqlQueryException          When MySQL refuses the commit or takes longer than the item's timeout, or
     *                                      the server ended the transaction, which then stays open here until it is
     *                                      rolled back
     * @throws TransactionCallbackException When an afterCommit callback fails, after the commit and every callback,
     *                                      with every failure; the transaction committed
     */
    public function commit(): void
    {
        $session = $this->session;
        $level = $session->transactionLevel();
        $baseLevel = $session->baseLevel();

        if ($baseLevel === $level) {
            throw new LogicException('No MySQL transaction is active.');
        }

        $session->assertOwned();
        $session->assertTransactionIntact();

        BoundedCommand::run($session, null, static function () use ($session, $level): void {
            if (1 === $level) {
                $session->pdo()->commit();
            } else {
                $session->pdo()->exec('RELEASE SAVEPOINT superkernel_' . ($level - 1));
            }
        });

        $session->leaveTransaction();

        // Inside a rollback scope the outermost transaction of the code is a savepoint, which commits as a transaction.
        if ($baseLevel + 1 < $level) {
            $session->callbacks->release($level);

            return;
        }

        $failures = TransactionCallbacks::invoke($session->callbacks->commit($level));

        if ([] !== $failures) {
            throw new TransactionCallbackException(true, $failures);
        }
    }

    /**
     * Roll back the transaction, or roll back to the innermost savepoint, and run the afterRollBack callbacks of that
     * level. The level drops even when this fails, and a failed rollback to a savepoint leaves the rest of the
     * transaction unable to run statements until it is rolled back to where it began.
     *
     * @throws LogicException               When no transaction is active, the coroutine has ended, or another
     *                                      coroutine uses this database
     * @throws MysqlQueryException          When MySQL refuses the rollback or takes longer than the item's timeout
     * @throws TransactionCallbackException When an afterRollBack callback fails after the rollback succeeded, with
     *                                      every failure, once every callback ran
     */
    public function rollBack(): void
    {
        $session = $this->session;
        $level = $session->transactionLevel();

        if ($session->baseLevel() === $level) {
            throw new LogicException('No MySQL transaction is active.');
        }

        // Another coroutine must leave this coroutine's transaction as it is.
        $session->assertOwned();

        try {
            // Once the server ended the transaction, its savepoints are gone and nothing is left to roll back, as when
            // a timeout closed the connection.
            if (!$session->aborted() && (1 === $level || !$session->transactionLost())) {
                BoundedCommand::run($session, null, static function () use ($session, $level): void {
                    $pdo = $session->pdo();

                    if (1 < $level) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT superkernel_' . ($level - 1));
                    } elseif ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                });
            }
        } catch (MysqlQueryException $exception) {
            $session->loseTransaction();

            throw $exception;
        } finally {
            $session->leaveTransaction();
            // The callbacks run however the rollback ended; a failure of the rollback itself takes precedence.
            $failures = TransactionCallbacks::invoke($session->callbacks->rollBack($level));
        }

        if ([] !== $failures) {
            throw new TransactionCallbackException(false, $failures);
        }
    }

    /**
     * Run the callback once the transaction commits: at the commit of the outermost transaction. A callback added in a
     * savepoint passes to the enclosing level when the savepoint is released, and is dropped when its level is rolled
     * back. Outside a transaction the callback runs at once. Inside a RollbackScope the same holds for the transactions
     * that the code begins, whose outermost commit releases a savepoint of the scope.
     *
     * Callbacks run in the order they were added, each also after an earlier one failed. The commit stands either way;
     * commit() then raises a TransactionCallbackException that holds every failure and says that the transaction
     * committed, so that code which retries a failed transaction does not run it again.
     *
     * @param callable(): void $callback
     *
     * @throws LogicException               When the coroutine has ended, or another coroutine uses this database
     * @throws TransactionCallbackException When the callback fails outside a transaction, after the statements before
     *                                      it committed
     */
    public function afterCommit(callable $callback): void
    {
        $session = $this->session;
        $session->assertOwned();
        $level = $session->transactionLevel();

        if ($session->baseLevel() === $level) {
            $failures = TransactionCallbacks::invoke([
                $callback(...),
            ]);

            if ([] !== $failures) {
                throw new TransactionCallbackException(true, $failures);
            }

            return;
        }

        $session->callbacks->addCommit($level, $callback(...));
    }

    /**
     * Run the callback when the transaction level that is active now is rolled back here, or the enclosing level after
     * its savepoint was released, and when the coroutine ends with the level open, since closing its connection rolls
     * the transaction back. A level is rolled back here also after the server ended the transaction itself, as on a
     * deadlock or with a statement that commits implicitly, and after a commit that took longer than its timeout, so
     * the callback runs even when the server committed the rows. Outside a transaction the callback is ignored. Inside
     * a RollbackScope the scope's transaction is the outermost level, so a callback added outside the code's
     * transactions, or held by the outermost one when it commits, runs when the scope rolls back.
     *
     * Callbacks run in the order they were added, innermost level first at the end of a coroutine, each also after an
     * earlier one failed. rollBack() then raises a TransactionCallbackException that holds every failure, unless the
     * rollback itself failed; transaction() reports the failure that ended it instead. At the end of the coroutine the
     * exception is raised by the pool's next borrow or by MysqlPool::close(), and a callback that runs then can no
     * longer use this database.
     *
     * @param callable(): void $callback
     *
     * @throws LogicException When the coroutine has ended, or another coroutine uses this database
     */
    public function afterRollBack(callable $callback): void
    {
        $session = $this->session;
        $session->assertOwned();
        $level = $session->transactionLevel();

        if (0 < $level) {
            $session->callbacks->addRollBack($level, $callback(...));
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
     * @throws Throwable      When the callback, beginning the transaction, or the commit fails, or a
     *                        TransactionCallbackException when an afterCommit callback fails after the commit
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

    /** Whether a transaction is open, not counting the transaction of a RollbackScope. */
    public function inTransaction(): bool
    {
        return $this->session->baseLevel() < $this->session->transactionLevel();
    }

    /** @return int The number of transactions and savepoints that are open, not counting a RollbackScope's */
    public function transactionLevel(): int
    {
        return $this->session->transactionLevel() - $this->session->baseLevel();
    }

    /**
     * Open the transaction of a rollback scope, for RollbackScope::begin().
     *
     * @internal
     *
     * @throws LogicException      When a transaction or a rollback scope is open, the coroutine has ended, or another
     *                             coroutine uses this database
     * @throws MysqlQueryException When MySQL refuses the transaction or takes longer than the item's timeout
     */
    public function beginRollbackScope(RollbackScope $scope): void
    {
        $session = $this->session;
        $session->assertOwned();

        if (null !== $session->rollbackScope()) {
            throw new LogicException('A rollback scope is already open on this MySQL database.');
        }

        if (0 < $session->transactionLevel()) {
            throw new LogicException('A rollback scope must begin outside a MySQL transaction.');
        }

        BoundedCommand::run($session, null, static function () use ($session): void {
            $session->pdo()->beginTransaction();
        });

        $session->enterTransaction();
        $session->setRollbackScope($scope);
    }

    /**
     * Roll back the transaction of a rollback scope, for RollbackScope::rollBack().
     *
     * @internal
     *
     * @throws LogicException               When the scope is no longer open, the coroutine has ended, or another
     *                                      coroutine uses this database
     * @throws MysqlQueryException          When MySQL refuses the rollback or takes longer than the item's timeout, or,
     *                                      with SQLSTATE 25000, the server had ended the scope's transaction itself
     * @throws TransactionCallbackException When an afterRollBack callback fails after the rollback, with every failure
     */
    public function rollBackScope(RollbackScope $scope): void
    {
        $session = $this->session;
        // Another coroutine must leave this coroutine's scope as it is.
        $session->assertOwned();

        if ($session->rollbackScope() !== $scope) {
            throw new LogicException('The rollback scope has already been rolled back.');
        }

        // A timeout closed the connection, which rolled everything back; otherwise the server may have committed the
        // statements before a statement that commits implicitly.
        $ended = !$session->aborted() && $session->transactionLost();

        try {
            if (!$session->aborted()) {
                BoundedCommand::run($session, null, static function () use ($session): void {
                    $pdo = $session->pdo();

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                });
            }
        } catch (MysqlQueryException $exception) {
            // The transaction may still be open at the server, so the connection must not serve another coroutine.
            $session->retire();

            throw $exception;
        } finally {
            while (0 < $session->transactionLevel()) {
                $session->leaveTransaction();
            }

            $session->setRollbackScope(null);
            // As at the end of a coroutine, the callbacks of every level run, innermost first, however the rollback
            // ended; a failure of the rollback itself takes precedence.
            $failures = TransactionCallbacks::invoke($session->callbacks->abandon());
        }

        if ($ended) {
            throw new MysqlQueryException(
                'The MySQL server ended the rollback scope\'s transaction, such as on a deadlock or with a statement'
                . ' that commits implicitly; what the scope ran before an implicit commit stays committed.',
                '25000',
                null,
            );
        }

        if ([] !== $failures) {
            throw new TransactionCallbackException(false, $failures);
        }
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
