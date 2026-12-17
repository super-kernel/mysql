<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Pool;

use DateTimeZone;
use InvalidArgumentException;
use SuperKernel\Attribute\Provider;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionValidator;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Connection\SocketHook;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Factory\MysqlConnectionFactory;
use SuperKernel\Mysql\Session\MysqlSession;
use SuperKernel\Pool\Contract\PoolInterface;
use SuperKernel\Pool\Exception\PoolException;
use SuperKernel\Pool\Pool;
use Swoole\Coroutine;
use Throwable;

use function date_default_timezone_get;
use function spl_object_id;

/** Owns configuration-specific pools and the database each coroutine holds for an item until it ends. */
#[Provider(MysqlPool::class)]
final class MysqlPool
{
    /** @var array<int, PoolInterface<MysqlConnection>> Pools keyed by their pool option */
    private array $pools = [];

    /** @var array<int, MysqlConfig> Retains item identities, and so their pool options' ids, for owned pools */
    private array $options = [];

    private readonly PendingFailure $pendingFailure;

    private readonly AcquisitionGuard $acquisitionGuard;

    private readonly string $owner;

    public function __construct()
    {
        $this->owner = OwnerIdentity::current();
        $this->pendingFailure = new PendingFailure();
        $this->acquisitionGuard = new AcquisitionGuard($this->owner, $this->pendingFailure);
    }

    /**
     * The same item shares one database within a coroutine, which returns or discards its connection when it ends.
     *
     * @return Database The coroutine's database, whose use must finish before the coroutine exits
     *
     * @throws InvalidArgumentException When one pool option serves conflicting configuration items
     * @throws Throwable                When validation, borrowing, or deferred cleanup fails
     */
    public function get(MysqlConfig $option): Database
    {
        $this->acquisitionGuard->assertOpen();
        $context = Coroutine::getContext();

        if (null === $context) {
            throw new PoolException('MySQL connection acquisition requires an active Swoole coroutine.');
        }

        $key = spl_object_id($option->poolOption);

        if (isset($this->options[$key]) && $this->options[$key] !== $option) {
            throw new InvalidArgumentException('A pool option cannot be reused with another MySQL configuration item.');
        }

        $storage = CoroutineSessions::of($context);
        $databases = $storage[$this] ?? [];

        if (!isset($databases[$key])) {
            if (!isset($this->pools[$key])) {
                MysqlOptionValidator::validate($option);
                $factory = $option->poolOption->factory();

                if ($factory instanceof MysqlConnectionFactory) {
                    $factory->bind($option);
                }

                $this->pools[$key] = new Pool($option->poolOption);
                $this->options[$key] = $option;
            }

            $pool = $this->pools[$key];
            // An idle connection was established earlier, so borrowing it checks the hook that connecting checks.
            SocketHook::assertEnabled($option);
            $connection = $pool->acquire();

            try {
                if (!$connection instanceof MysqlConnection) {
                    throw new MysqlConnectionException('The MySQL pool returned an incompatible connection.');
                }

                $this->acquisitionGuard->assertOpen();
                $session = new MysqlSession(
                    $connection,
                    $pool,
                    new DateTimeZone($option->timezone ?? date_default_timezone_get()),
                    $option->statementTimeout,
                );
            } catch (Throwable $exception) {
                try {
                    $pool->discard($connection);
                } catch (Throwable $cleanupFailure) {
                    $this->pendingFailure->record($cleanupFailure);
                }

                throw $exception;
            }

            $databases[$key] = new Database($session);
            $storage[$this] = $databases;
            Coroutine::defer(function () use ($session): void {
                try {
                    $session->finish();
                } catch (Throwable $exception) {
                    $this->pendingFailure->record($exception);
                }
            });
        }

        return $databases[$key];
    }

    /**
     * Permanently close every pool. Databases in use keep their connections until their coroutines end.
     * Repeated calls retry failed connection cleanup, including failures after an earlier shutdown pass.
     *
     * @throws Throwable When a deferred cleanup, owning-context check, or pool shutdown fails
     */
    public function close(): void
    {
        OwnerGuard::assert($this->owner);
        $failure = $this->pendingFailure->take();
        $this->acquisitionGuard->close();

        foreach ($this->pools as $pool) {
            try {
                $pool->close();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        $pendingFailure = $this->pendingFailure->take();
        $failure ??= $pendingFailure;

        if (null !== $failure) {
            throw $failure;
        }
    }
}
