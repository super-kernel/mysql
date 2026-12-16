<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use LogicException;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Pool\Contract\ConnectionInterface;
use SuperKernel\Pool\Contract\PoolInterface;
use Throwable;

/** @implements PoolInterface<MysqlConnection> */
final class RecordingPool implements PoolInterface
{
    private bool $closed = false;

    public int $acquisitions = 0;

    public ?Throwable $discardFailure = null;

    /** @var list<ConnectionInterface> */
    public array $released = [];

    /** @var list<ConnectionInterface> */
    public array $discarded = [];

    public function __construct(public readonly MysqlConnection $connection)
    {
    }

    public function acquire(?float $timeout = null): ConnectionInterface
    {
        ++$this->acquisitions;

        return $this->connection;
    }

    public function release(ConnectionInterface $connection): void
    {
        $this->released[] = $connection;
    }

    public function discard(ConnectionInterface $connection): void
    {
        $this->discarded[] = $connection;

        if (null !== $this->discardFailure) {
            throw $this->discardFailure;
        }
    }

    public function maintain(int $minimumIdle = 0): void
    {
        throw new LogicException('The recording pool does not support maintenance.');
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }
}
