<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Factory;

use InvalidArgumentException;
use LogicException;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Pool\Contract\ConnectionFactoryInterface;

/** @implements ConnectionFactoryInterface<MysqlConnection> */
final readonly class MysqlConnectionFactory implements ConnectionFactoryInterface
{
    private MysqlConfig $option;

    public function __construct(?MysqlConfig $option = null)
    {
        if (null !== $option) {
            $this->option = $option;
        }
    }

    /**
     * Bind after MysqlConfig assembly so its PoolOption can contain this factory without a configuration copy.
     *
     * @throws InvalidArgumentException When the factory already belongs to another item
     */
    public function bind(MysqlConfig $option): void
    {
        if (isset($this->option) && $this->option !== $option) {
            throw new InvalidArgumentException('A MySQL connection factory belongs to one MySQL configuration item.');
        }

        $this->option ??= $option;
    }

    /** @throws LogicException When no MySQL item has been bound before connection creation */
    public function create(): MysqlConnection
    {
        if (!isset($this->option)) {
            throw new LogicException('Bind a MySQL configuration item before creating a connection.');
        }

        return new MysqlConnection($this->option);
    }
}
