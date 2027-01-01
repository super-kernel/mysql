<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Session;

use Closure;
use Throwable;

use function krsort;

/**
 * Holds the callbacks of a session's open transaction levels until the outermost transaction commits or a level is
 * rolled back.
 *
 * @internal
 */
final class TransactionCallbacks
{
    /** @var array<int, list<Closure(): void>> Callbacks for the outermost commit, keyed by the level that holds them */
    private array $commit = [];

    /** @var array<int, list<Closure(): void>> Callbacks for a rollback, keyed by the level that holds them */
    private array $rollBack = [];

    /** @param Closure(): void $callback */
    public function addCommit(int $level, Closure $callback): void
    {
        $this->commit[$level][] = $callback;
    }

    /** @param Closure(): void $callback */
    public function addRollBack(int $level, Closure $callback): void
    {
        $this->rollBack[$level][] = $callback;
    }

    /** Hand the callbacks of a released savepoint to the level that encloses it, after the ones it holds. */
    public function release(int $level): void
    {
        foreach ($this->commit[$level] ?? [] as $callback) {
            $this->commit[$level - 1][] = $callback;
        }

        foreach ($this->rollBack[$level] ?? [] as $callback) {
            $this->rollBack[$level - 1][] = $callback;
        }

        unset($this->commit[$level], $this->rollBack[$level]);
    }

    /**
     * Take the commit callbacks of a level that committed as the outermost transaction. Its rollback callbacks are
     * dropped, or pass to the level below, which only a rollback scope holds and whose rollback undoes the commit.
     *
     * @return list<Closure(): void> The commit callbacks to run now that the level committed
     */
    public function commit(int $level): array
    {
        $callbacks = $this->commit[$level] ?? [];
        unset($this->commit[$level]);

        if (1 === $level) {
            $this->rollBack = [];
        } else {
            $this->release($level);
        }

        return $callbacks;
    }

    /** @return list<Closure(): void> The rollback callbacks of the level; its commit callbacks are dropped */
    public function rollBack(int $level): array
    {
        $callbacks = $this->rollBack[$level] ?? [];
        unset($this->commit[$level], $this->rollBack[$level]);

        return $callbacks;
    }

    /** @return list<Closure(): void> The rollback callbacks of every open level, innermost first, and none to commit */
    public function abandon(): array
    {
        krsort($this->rollBack);
        $callbacks = [];

        foreach ($this->rollBack as $levelCallbacks) {
            foreach ($levelCallbacks as $callback) {
                $callbacks[] = $callback;
            }
        }

        $this->commit = [];
        $this->rollBack = [];

        return $callbacks;
    }

    /**
     * Run every callback in order, also after one of them fails.
     *
     * @param list<Closure(): void> $callbacks
     *
     * @return list<Throwable> Every failure, in the order the callbacks ran; none when every callback returned
     */
    public static function invoke(array $callbacks): array
    {
        $failures = [];

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                $failures[] = $exception;
            }
        }

        return $failures;
    }
}
