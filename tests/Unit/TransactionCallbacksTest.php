<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SuperKernel\Mysql\Session\TransactionCallbacks;

final class TransactionCallbacksTest extends TestCase
{
    public function testAReleasedSavepointHandsItsCallbacksToTheEnclosingLevelAfterItsOwn(): void
    {
        $log = [];
        $callbacks = new TransactionCallbacks();
        $callbacks->addCommit(1, self::record($log, 'outer commit'));
        $callbacks->addRollBack(1, self::record($log, 'outer rollback'));
        $callbacks->addCommit(2, self::record($log, 'inner commit'));
        $callbacks->addRollBack(2, self::record($log, 'inner rollback'));

        $callbacks->release(2);

        self::assertSame([], TransactionCallbacks::invoke($callbacks->rollBack(1)));
        self::assertSame([
            'outer rollback',
            'inner rollback',
        ], $log);
        self::assertSame([], $callbacks->commit(1));
    }

    public function testTheOutermostCommitReturnsItsCommitCallbacksAndDropsEveryRollBackCallback(): void
    {
        $log = [];
        $callbacks = new TransactionCallbacks();
        $callbacks->addCommit(1, self::record($log, 'first'));
        $callbacks->addRollBack(1, self::record($log, 'rollback'));
        $callbacks->addCommit(1, self::record($log, 'second'));

        self::assertSame([], TransactionCallbacks::invoke($callbacks->commit(1)));
        self::assertSame([
            'first',
            'second',
        ], $log);
        self::assertSame([], $callbacks->rollBack(1));
        self::assertSame([], $callbacks->abandon());
    }

    public function testALevelAboveARollbackScopeCommitsAsTheOutermostAndHandsItsRollBackCallbacksToTheScope(): void
    {
        $log = [];
        $callbacks = new TransactionCallbacks();
        $callbacks->addRollBack(1, self::record($log, 'scope rollback'));
        $callbacks->addCommit(2, self::record($log, 'commit'));
        $callbacks->addRollBack(2, self::record($log, 'rollback after the commit'));

        self::assertSame([], TransactionCallbacks::invoke($callbacks->commit(2)));
        self::assertSame([
            'commit',
        ], $log);

        self::assertSame([], TransactionCallbacks::invoke($callbacks->rollBack(1)));
        self::assertSame([
            'commit',
            'scope rollback',
            'rollback after the commit',
        ], $log);
        self::assertSame([], $callbacks->abandon());
    }

    public function testARolledBackLevelReturnsItsRollBackCallbacksAndDropsItsCommitCallbacks(): void
    {
        $log = [];
        $callbacks = new TransactionCallbacks();
        $callbacks->addCommit(1, self::record($log, 'outer commit'));
        $callbacks->addCommit(2, self::record($log, 'inner commit'));
        $callbacks->addRollBack(2, self::record($log, 'inner rollback'));

        self::assertSame([], TransactionCallbacks::invoke($callbacks->rollBack(2)));
        self::assertSame([
            'inner rollback',
        ], $log);

        self::assertSame([], TransactionCallbacks::invoke($callbacks->commit(1)));
        self::assertSame([
            'inner rollback',
            'outer commit',
        ], $log);
    }

    public function testAnAbandonedTransactionReturnsEveryRollBackCallbackInnermostLevelFirst(): void
    {
        $log = [];
        $callbacks = new TransactionCallbacks();
        $callbacks->addRollBack(1, self::record($log, 'level 1, first'));
        $callbacks->addRollBack(2, self::record($log, 'level 2'));
        $callbacks->addCommit(2, self::record($log, 'commit'));
        $callbacks->addRollBack(1, self::record($log, 'level 1, second'));
        $callbacks->addRollBack(3, self::record($log, 'level 3'));

        self::assertSame([], TransactionCallbacks::invoke($callbacks->abandon()));
        self::assertSame([
            'level 3',
            'level 2',
            'level 1, first',
            'level 1, second',
        ], $log);
        self::assertSame([], $callbacks->commit(1));
    }

    public function testRunsEveryCallbackAndReturnsEveryFailureInOrder(): void
    {
        $log = [];
        $first = new RuntimeException('first');

        $second = new RuntimeException('second');

        $failures = TransactionCallbacks::invoke([
            static function () use ($first): never {
                throw $first;
            },
            self::record($log, 'runs after a failure'),
            static function () use ($second): never {
                throw $second;
            },
        ]);

        self::assertSame([
            $first,
            $second,
        ], $failures);
        self::assertSame([
            'runs after a failure',
        ], $log);
    }

    /**
     * @param list<string> $log
     *
     * @return Closure(): void
     */
    private static function record(array &$log, string $entry): Closure
    {
        return static function () use (&$log, $entry): void {
            $log[] = $entry;
        };
    }
}
