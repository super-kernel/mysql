<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use SuperKernel\Mysql\Connection\Deadline;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use Swoole\Coroutine;
use Throwable;

use function ini_get;
use function ini_set;
use function microtime;

final class DeadlineTest extends CoroutineTestCase
{
    public function testOutsideACoroutineNothingIsCancelled(): void
    {
        $deadline = new Deadline(3);
        $deadline->settle();

        self::assertFalse($deadline->armed());
        self::assertFalse($deadline->expired());
    }

    /** @throws Throwable When the coroutine fails otherwise */
    public function testWithoutALimitNothingIsCancelled(): void
    {
        $this->runCoroutine(static function (): void {
            $deadline = new Deadline(null);

            self::assertFalse($deadline->armed());
            self::assertTrue(Coroutine::sleep(0.01));

            $deadline->settle();
            self::assertFalse($deadline->expired());
        });
    }

    /** @throws Throwable When the coroutine fails otherwise */
    public function testCancelsTheWaitOfItsCoroutineAtTheLimit(): void
    {
        $this->runCoroutine(static function (): void {
            $start = microtime(true);
            $deadline = new Deadline(0.2);

            self::assertTrue($deadline->armed());
            self::assertFalse(Coroutine::sleep(3), 'The deadline cancels the waiting coroutine.');
            self::assertTrue($deadline->expired());
            self::assertLessThan(1.0, microtime(true) - $start);

            $deadline->settle();
            self::assertTrue(Coroutine::sleep(0.01), 'The coroutine waits normally afterwards.');
        });
    }

    /** @throws Throwable When the coroutine fails otherwise */
    public function testASettledDeadlineCancelsNothing(): void
    {
        $this->runCoroutine(static function (): void {
            $deadline = new Deadline(0.1);
            $deadline->settle();
            $deadline->settle();

            self::assertTrue(Coroutine::sleep(0.2), 'Nothing cancels the coroutine after its work.');
            self::assertFalse($deadline->expired());
        });
    }

    /** @throws Throwable When the coroutine fails otherwise */
    public function testCancelsTheNextWaitOfACoroutineThatWasBusyAtTheLimit(): void
    {
        $preemptive = (string) ini_get('swoole.enable_preemptive_scheduler');
        ini_set('swoole.enable_preemptive_scheduler', '1');

        try {
            $this->runCoroutine(static function (): void {
                $start = microtime(true);
                $deadline = new Deadline(0.1);

                do {
                    $busy = microtime(true) - $start;
                } while (0.3 > $busy);

                self::assertFalse($deadline->expired(), 'A paused coroutine waits for nothing to cancel.');
                self::assertFalse(Coroutine::sleep(3));
                // The IDE assumes expired() is unchanged, but the deadline's coroutine expires it during the sleep.
                /* @noinspection PhpConditionAlreadyCheckedInspection */
                self::assertTrue($deadline->expired());
                self::assertLessThan(1.0, microtime(true) - $start);

                $deadline->settle();
            });
        } finally {
            ini_set('swoole.enable_preemptive_scheduler', $preemptive);
        }
    }
}
