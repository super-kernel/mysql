<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use SuperKernel\Mysql\Connection\ConnectDeadline;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use Swoole\Coroutine;
use Throwable;

use function microtime;

final class ConnectDeadlineTest extends CoroutineTestCase
{
    public function testOutsideACoroutineOnlyTheDriverBoundApplies(): void
    {
        $deadline = new ConnectDeadline(3);
        $deadline->settle();

        self::assertSame(3, $deadline->driverTimeout());
        self::assertFalse($deadline->expired());
    }

    /** @throws Throwable When the coroutine fails otherwise */
    public function testCancelsTheWaitOfItsCoroutineAtTheDeadline(): void
    {
        $this->runCoroutine(static function (): void {
            $start = microtime(true);
            $deadline = new ConnectDeadline(1);

            self::assertSame(2, $deadline->driverTimeout(), 'The driver bound lies beyond the deadline.');
            self::assertFalse(Coroutine::sleep(3), 'The deadline cancels the waiting coroutine.');
            self::assertTrue($deadline->expired());
            self::assertLessThan(2.0, microtime(true) - $start);

            $deadline->settle();
            self::assertTrue(Coroutine::sleep(0.01), 'The coroutine waits normally afterwards.');
        });
    }

    /** @throws Throwable When the coroutine fails otherwise */
    public function testASettledDeadlineCancelsNothing(): void
    {
        $this->runCoroutine(static function (): void {
            $deadline = new ConnectDeadline(1);
            $deadline->settle();
            $deadline->settle();

            self::assertTrue(Coroutine::sleep(1.5), 'Nothing cancels the coroutine after its setup.');
            self::assertFalse($deadline->expired());
        });
    }
}
