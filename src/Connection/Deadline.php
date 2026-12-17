<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * Cancels what the current coroutine waits for once its MySQL work takes longer than a limit.
 *
 * The driver bounds only the TCP connection and then waits for each answer up to mysqlnd.net_read_timeout, a day by
 * default, so a silent server or an endless statement would hold the coroutine that long. Outside a coroutine nothing
 * can cancel the work, and without a limit nothing does.
 *
 * @internal
 */
final class Deadline
{
    private bool $settled = false;

    private bool $expired = false;

    private readonly ?Channel $settlement;

    /** Arm the deadline for the work that the current coroutine starts; null sets no limit. */
    public function __construct(?float $seconds)
    {
        $coroutine = Coroutine::getCid();
        $this->settlement = null !== $seconds && 0 < $coroutine ? new Channel(1) : null;

        if (null === $this->settlement) {
            return;
        }

        $settlement = $this->settlement;
        Coroutine::create(function () use ($settlement, $seconds, $coroutine): void {
            if (false !== $settlement->pop($seconds)) {
                return;
            }

            while (!$this->settled) {
                // Cancelling resumes the coroutine at once, so it must already see that the deadline expired.
                $this->expired = true;

                if (Coroutine::cancel($coroutine)) {
                    return;
                }

                // Swoole's preemptive scheduler paused the coroutine while it was busy; try again until it waits.
                $this->expired = false;
                Coroutine::sleep(0.001);
            }
        });
    }

    /** Whether the deadline can cancel the work, which takes a limit and a coroutine. */
    public function armed(): bool
    {
        return null !== $this->settlement;
    }

    /** End the deadline once the work has succeeded or failed; later calls do nothing. */
    public function settle(): void
    {
        if ($this->settled) {
            return;
        }

        $this->settled = true;
        $this->settlement?->push(true);
    }

    /** Whether the limit passed before the work settled, cancelling it. */
    public function expired(): bool
    {
        return $this->expired;
    }
}
