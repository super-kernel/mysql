<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Support;

use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

use function is_string;

use const AF_INET;
use const SOCK_STREAM;

/** Forwards TCP connections to a server until it falls silent, like a network that drops every packet. */
final class SilentProxy
{
    public readonly int $port;

    private readonly Socket $listener;

    /** @var list<Socket> */
    private array $sockets = [];

    private bool $silent = false;

    /** @throws RuntimeException When the proxy cannot listen */
    public function __construct(private readonly string $host, private readonly int $target)
    {
        $this->listener = new Socket(AF_INET, SOCK_STREAM);

        if (!$this->listener->bind('127.0.0.1') || !$this->listener->listen()) {
            throw new RuntimeException('The proxy cannot listen.');
        }

        $this->port = $this->listener->getsockname()['port'];
        Coroutine::create(function (): void {
            while (($client = $this->listener->accept(-1)) instanceof Socket) {
                $server = new Socket(AF_INET, SOCK_STREAM);
                $server->connect($this->host, $this->target);

                foreach ([
                    [
                        $client,
                        $server,
                    ],
                    [
                        $server,
                        $client,
                    ],
                ] as [$from, $to]) {
                    $this->sockets[] = $from;
                    Coroutine::create(function () use ($from, $to): void {
                        while (is_string($data = $from->recv(65536, -1)) && '' !== $data) {
                            if (!$this->silent) {
                                $to->sendAll($data);
                            }
                        }

                        $to->close();
                    });
                }
            }
        });
    }

    /** Drop everything from now on, while connections stay open and new ones are still accepted. */
    public function silence(): void
    {
        $this->silent = true;
    }

    public function close(): void
    {
        $this->listener->close();

        foreach ($this->sockets as $socket) {
            $socket->close();
        }
    }
}
