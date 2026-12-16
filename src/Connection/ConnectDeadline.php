<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * Cancels the setup of a connection in a coroutine when it takes longer than the connect timeout.
 *
 * The driver bounds only the TCP connection by the timeout and then waits for the server's handshake up to
 * mysqlnd.net_read_timeout, a day by default, so a server that accepts a connection without answering would hold the
 * coroutine that long. Outside a coroutine nothing can cancel the setup, and only the driver's bound applies.
 *
 * @internal
 */
final class ConnectDeadline
{
    private bool $settled = false;

    private bool $expired = false;

    private readonly ?Channel $settlement;

    /** Arm the deadline for the setup that the current coroutine starts. */
    public function __construct(private readonly int $seconds)
    {
        $coroutine = Coroutine::getCid();
        $this->settlement = 0 < $coroutine ? new Channel(1) : null;

        if (null === $this->settlement) {
            return;
        }

        $settlement = $this->settlement;
        Coroutine::create(function () use ($settlement, $coroutine): void {
            if (false === $settlement->pop($this->seconds) && !$this->settled) {
                $this->expired = true;
                Coroutine::cancel($coroutine);
            }
        });
    }

    /**
     * The timeout for the driver's TCP connection. In a coroutine it is one second beyond the deadline, so that the
     * deadline ends a slow setup in every phase and reports it the same way.
     */
    public function driverTimeout(): int
    {
        return null === $this->settlement ? $this->seconds : $this->seconds + 1;
    }

    /** End the deadline once the setup has succeeded or failed; later calls do nothing. */
    public function settle(): void
    {
        if ($this->settled) {
            return;
        }

        $this->settled = true;
        $this->settlement?->push(true);
    }

    /** Whether the deadline passed before the setup settled, cancelling it. */
    public function expired(): bool
    {
        return $this->expired;
    }
}
