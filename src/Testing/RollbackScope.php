<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Testing;

use LogicException;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Exception\TransactionCallbackException;
use Throwable;

/**
 * Keeps what a test runs on one coroutine's database from reaching the server for good: the scope opens a transaction,
 * and everything that the coroutine runs on the database until the scope rolls back runs inside it and is undone. It
 * needs no test framework.
 *
 * Code that gets the same item's database in the same coroutine, such as through MysqlFactory, gets this database and
 * runs inside the scope. Its transactions become savepoints of the scope's transaction but behave as transactions:
 * inTransaction() and transactionLevel() leave the scope out, commit() and rollBack() outside them raise the
 * LogicException they raise outside a transaction, and afterCommit() callbacks run when the outermost of them commits,
 * or at once outside them. The scope's rollback undoes those commits, so it runs the afterRollBack() callbacks that
 * were added outside the code's transactions or held by their commits, as the end of a coroutine runs them for an
 * open transaction.
 *
 * Other coroutines and connections do not see what the scope writes, nor does it undo what they write, and the locks
 * that it takes stay held until it rolls back. A statement that commits implicitly, such as CREATE TABLE, commits
 * what the scope ran before it, so create tables before the scope begins.
 */
final class RollbackScope
{
    private function __construct(private readonly Database $database)
    {
    }

    /**
     * Open a rollback scope on the database, outside any transaction.
     *
     * @throws LogicException      When a transaction or a rollback scope is open on the database, its coroutine has
     *                             ended, or another coroutine uses it
     * @throws MysqlQueryException When MySQL refuses the transaction or takes longer than the item's timeout
     */
    public static function begin(Database $database): self
    {
        $scope = new self($database);
        $database->beginRollbackScope($scope);

        return $scope;
    }

    /**
     * Run the callback in a rollback scope on the database, and roll the scope back however the callback ends. A
     * failure of the callback takes precedence over a failure of the rollback.
     *
     * @template T
     *
     * @param callable(Database): T $callback
     *
     * @return T The callback's result
     *
     * @throws LogicException When a transaction or a rollback scope is open on the database, its coroutine has ended,
     *                        or another coroutine uses it
     * @throws Throwable      When the callback fails, or the rollback fails as rollBack() describes
     */
    public static function run(Database $database, callable $callback): mixed
    {
        $scope = self::begin($database);
        $failure = null;

        try {
            return $callback($database);
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        } finally {
            try {
                $scope->rollBack();
            } catch (Throwable $rollBackFailure) {
                // The failure that ended the callback is the one to report; the scope rolled back either way.
                if (null === $failure) {
                    throw $rollBackFailure;
                }
            }
        }
    }

    /**
     * Roll back everything that ran on the database since the scope began, with every transaction that is still open
     * in it, and run the afterRollBack callbacks still held, innermost level first. The scope is closed afterwards,
     * also when this fails, unless another coroutine called it.
     *
     * @throws LogicException               When the scope has already been rolled back, the database's coroutine has
     *                                      ended, or another coroutine uses it
     * @throws MysqlQueryException          When MySQL refuses the rollback or takes longer than the item's timeout,
     *                                      or, with SQLSTATE 25000, the server had ended the scope's transaction itself,
     *                                      as on a deadlock or an implicit commit
     * @throws TransactionCallbackException When an afterRollBack callback fails after the rollback, with every failure
     */
    public function rollBack(): void
    {
        $this->database->rollBackScope($this);
    }
}
