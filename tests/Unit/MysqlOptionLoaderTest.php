<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use stdClass;
use SuperKernel\Config\Exception\ConfigurationNotFoundException;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;
use SuperKernel\Mysql\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;

final class MysqlOptionLoaderTest extends TestCase
{
    /** @throws ContainerExceptionInterface When an item cannot be loaded */
    public function testReturnsEachNamedItemUnchanged(): void
    {
        $primary = MysqlOptions::create();
        $archive = MysqlOptions::create(database: 'archive');
        $loader = new MysqlOptionLoader(new ConfigurationRegistry([
            'primary' => $primary,
            'archive' => $archive,
        ]));

        self::assertSame($primary, $loader->get());
        self::assertSame($primary, $loader->get('primary'));
        self::assertSame($archive, $loader->get('archive'));
    }

    /** @throws ContainerExceptionInterface When the name is not found, as the test expects */
    public function testAnUnknownNameIsNotFound(): void
    {
        $loader = new MysqlOptionLoader(new ConfigurationRegistry([
            'primary' => MysqlOptions::create(),
        ]));

        $this->expectException(ConfigurationNotFoundException::class);
        $this->expectExceptionMessageIs('No MySQL configuration item is named "missing".');

        $loader->get('missing');
    }

    /** @throws ContainerExceptionInterface When no default item exists, as the test expects */
    public function testAMissingDefaultItemIsNotFound(): void
    {
        $loader = new MysqlOptionLoader(new ConfigurationRegistry([]));

        $this->expectException(ConfigurationNotFoundException::class);
        $this->expectExceptionMessageIs('No default MySQL configuration item is declared.');

        $loader->get();
    }

    /** @throws ContainerExceptionInterface When the item is rejected, as the test expects */
    public function testAnItemOfAnotherClassIsRejected(): void
    {
        $loader = new MysqlOptionLoader(new ConfigurationRegistry([
            'primary' => new stdClass(),
        ]));

        $this->expectException(InvalidMysqlConfigurationException::class);
        $this->expectExceptionMessageIs('The MySQL configuration item must be a MysqlConfig.');

        $loader->get();
    }

    /** @throws ContainerExceptionInterface When the item is rejected for anything but its port */
    public function testAnInvalidItemIsRejectedOnEveryRequest(): void
    {
        $loader = new MysqlOptionLoader(new ConfigurationRegistry([
            'primary' => MysqlOptions::create(port: 0),
        ]));

        foreach ([
            1,
            2,
        ] as $request) {
            try {
                $loader->get();
                self::fail('Request ' . $request . ' must reject the invalid port.');
            } catch (InvalidMysqlConfigurationException $exception) {
                self::assertSame('The MySQL TCP port must be between 1 and 65535.', $exception->getMessage());
            }
        }
    }
}
