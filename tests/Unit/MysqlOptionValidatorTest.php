<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionValidator;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;
use SuperKernel\Mysql\Factory\MysqlConnectionFactory;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Pool\Capacity\CoroutineCapacity;
use SuperKernel\Pool\Config\PoolOption;

use const INF;
use const NAN;

final class MysqlOptionValidatorTest extends TestCase
{
    /** @return iterable<string, array{MysqlConfig, string}> */
    public static function invalidOptions(): iterable
    {
        $host = 'The MySQL host must be non-empty and contain no NUL bytes or semicolons.';
        $database = 'The MySQL database must be non-empty and contain no NUL bytes or semicolons when it is given.';
        $statementTimeout = 'The MySQL statement timeout must be finite and at least 0.001 seconds when it is given.';

        yield 'blank host' => [
            MysqlOptions::create(host: ' '),
            $host,
        ];
        yield 'host with a semicolon' => [
            MysqlOptions::create(host: 'db;port=1'),
            $host,
        ];
        yield 'port zero' => [
            MysqlOptions::create(port: 0),
            'The MySQL TCP port must be between 1 and 65535.',
        ];
        yield 'port above the range' => [
            MysqlOptions::create(port: 65536),
            'The MySQL TCP port must be between 1 and 65535.',
        ];
        yield 'empty database' => [
            MysqlOptions::create(database: ''),
            $database,
        ];
        yield 'database with a semicolon' => [
            MysqlOptions::create(database: 'app;charset=latin1'),
            $database,
        ];
        yield 'empty username' => [
            MysqlOptions::create(username: ''),
            'The MySQL username must be non-empty and contain no NUL bytes.',
        ];
        yield 'password with a NUL byte' => [
            MysqlOptions::create(password: "secret\0"),
            'The MySQL password must contain no NUL bytes.',
        ];
        yield 'charset with a quote' => [
            MysqlOptions::create(charset: "utf8mb4'"),
            'The MySQL charset must consist of letters, digits, and underscores.',
        ];
        yield 'collation with a space' => [
            MysqlOptions::create(collation: 'utf8mb4 bin'),
            'The MySQL collation must consist of letters, digits, and underscores.',
        ];
        yield 'time zone with a quote' => [
            MysqlOptions::create(timezone: "UTC'"),
            'The MySQL time zone must be an offset such as +08:00 or a zone name such as UTC.',
        ];
        yield 'connect timeout of zero seconds' => [
            MysqlOptions::create(connectTimeout: 0),
            'The MySQL connect timeout must be at least one second.',
        ];
        yield 'statement timeout of zero seconds' => [
            MysqlOptions::create(statementTimeout: 0.0),
            $statementTimeout,
        ];
        yield 'statement timeout below a millisecond' => [
            MysqlOptions::create(statementTimeout: 0.0009),
            $statementTimeout,
        ];
        yield 'infinite statement timeout' => [
            MysqlOptions::create(statementTimeout: INF),
            $statementTimeout,
        ];
        yield 'statement timeout that is no number' => [
            MysqlOptions::create(statementTimeout: NAN),
            $statementTimeout,
        ];
        yield 'no connections' => [
            MysqlOptions::create(maxConnections: 0),
            'The MySQL pool must allow at least one connection.',
        ];
        yield 'negative wait timeout' => [
            MysqlOptions::create(waitTimeout: -1.0),
            'The MySQL pool wait timeout must be finite and non-negative.',
        ];
        yield 'capacity unlike the limit' => [
            new MysqlConfig(new PoolOption(new MysqlConnectionFactory(), new CoroutineCapacity(2), 1)),
            'The MySQL pool capacity must match its connection limit.',
        ];
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsAnInvalidSetting(MysqlConfig $config, string $message): void
    {
        $this->expectException(InvalidMysqlConfigurationException::class);
        $this->expectExceptionMessageIs($message);

        MysqlOptionValidator::validate($config);
    }

    /** @return iterable<string, array{MysqlConfig}> */
    public static function validOptions(): iterable
    {
        yield 'defaults' => [
            new MysqlConfig(new PoolOption(new MysqlConnectionFactory(), new CoroutineCapacity(1), 1)),
        ];
        yield 'no database' => [
            MysqlOptions::create(database: null),
        ];
        yield 'offset time zone and collation' => [
            MysqlOptions::create(collation: 'utf8mb4_unicode_ci', timezone: '+08:00'),
        ];
        yield 'shortest statement timeout' => [
            MysqlOptions::create(statementTimeout: 0.001),
        ];
        yield 'named time zone through a Unix socket' => [
            MysqlOptions::create(host: 'localhost', timezone: 'Asia/Shanghai'),
        ];
    }

    #[DataProvider('validOptions')]
    public function testAcceptsValidSettings(MysqlConfig $config): void
    {
        MysqlOptionValidator::validate($config);

        $this->addToAssertionCount(1);
    }
}
