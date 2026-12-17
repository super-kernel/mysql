<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Connection;

use PDO;
use Pdo\Mysql;
use PDOException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Pool\Contract\ConnectionInterface;
use Swoole\Coroutine;
use Throwable;

use function hrtime;
use function is_array;

/** A pooled MySQL connection whose PDO handle opens on first borrowing and closes with the connection. */
final class MysqlConnection implements ConnectionInterface
{
    private ?Mysql $pdo = null;

    private ?ServerThread $thread = null;

    private bool $aborted = false;

    public function __construct(private readonly MysqlConfig $option)
    {
    }

    /** @throws MysqlConnectionException When the socket hook is off in a coroutine, or connecting or setup fails */
    public function connect(): void
    {
        $this->pdo ??= PdoConnector::connect($this->option);
        $this->aborted = false;
    }

    /**
     * Return the PDO handle for the current exclusive borrower.
     *
     * @throws MysqlConnectionException When no established connection is available
     */
    public function pdo(): Mysql
    {
        return $this->pdo ?? throw new MysqlConnectionException(
            $this->aborted
                ? 'The MySQL connection was closed when a statement took longer than its timeout; another coroutine'
                    . ' gets a new one.'
                : 'The MySQL connection is not established.',
        );
    }

    /** Whether the server answers, in a coroutine within the statement timeout when the item has one. */
    public function isHealthy(): bool
    {
        if (null === $this->pdo) {
            return false;
        }

        $deadline = new Deadline($this->option->statementTimeout);

        try {
            $statement = $this->pdo->query('SELECT 1');

            return false !== $statement && 1 === (int) $statement->fetchColumn();
        } catch (PDOException) {
            return false;
        } finally {
            $deadline->settle();
        }
    }

    /** @throws MysqlConnectionException When the replacement connection cannot be established */
    public function reconnect(): void
    {
        $this->pdo = null;
        $this->thread = null;
        $this->pdo = PdoConnector::connect($this->option);
        $this->aborted = false;
    }

    /** Dropping the only handle closes the connection, which also rolls back an unfinished transaction. */
    public function close(): void
    {
        $this->pdo = null;
        $this->thread = null;
    }

    /**
     * Learn which server thread serves the connection, so that abort() can end it. It asks the server once.
     *
     * @internal
     *
     * @throws MysqlConnectionException When no established connection is available
     * @throws PDOException             When the server does not answer
     */
    public function identify(): void
    {
        if (null !== $this->thread) {
            return;
        }

        $statement = $this->pdo()->query('SELECT CONNECTION_ID(), @@server_uuid');
        $identity = false === $statement ? false : $statement->fetch(PDO::FETCH_NUM);

        if (is_array($identity)) {
            $this->thread = new ServerThread((int) $identity[0], (string) $identity[1], hrtime(true));
        }
    }

    /**
     * Close the connection during a statement. The server would still run the statement to its end, holding its locks,
     * so another connection ends it there without keeping the caller waiting.
     *
     * @internal
     */
    public function abort(): void
    {
        $thread = $this->thread;
        $option = $this->option;
        $this->close();
        $this->aborted = true;

        if (null === $thread) {
            return;
        }

        Coroutine::create(static function () use ($thread, $option): void {
            try {
                $thread->kill($option);
            } catch (Throwable) {
                // The caller already reports the timeout; without the server's help the statement's outcome is open.
            }
        });
    }

    /**
     * Whether abort() closed the connection, which also rolls back its transaction.
     *
     * @internal
     */
    public function aborted(): bool
    {
        return $this->aborted;
    }
}
