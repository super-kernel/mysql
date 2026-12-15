<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Connection\MysqlConnection;
use SuperKernel\Mysql\Factory\MysqlConnectionFactory;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;

final class MysqlConnectionFactoryTest extends TestCase
{
    public function testCreatesUnopenedConnectionsForTheBoundItem(): void
    {
        $option = MysqlOptions::create(port: 1);
        $factory = new MysqlConnectionFactory();
        $factory->bind($option);
        $factory->bind($option);

        $connection = $factory->create();

        self::assertInstanceOf(MysqlConnection::class, $connection);
        self::assertNotSame($connection, $factory->create());
        self::assertFalse($connection->isHealthy(), 'Creating a connection opens nothing.');
    }

    public function testBelongsToOneItem(): void
    {
        $factory = new MysqlConnectionFactory(MysqlOptions::create());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('A MySQL connection factory belongs to one MySQL configuration item.');

        $factory->bind(MysqlOptions::create());
    }

    public function testCannotCreateBeforeBinding(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Bind a MySQL configuration item before creating a connection.');

        new MysqlConnectionFactory()->create();
    }
}
