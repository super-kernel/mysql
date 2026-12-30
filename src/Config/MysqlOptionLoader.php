<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Config;

use Psr\Container\ContainerExceptionInterface;
use SuperKernel\Config\Exception\ConfigurationNotFoundException;
use SuperKernel\Contract\ConfigInterface;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;

use function sprintf;

/** Applies MySQL validation to named items owned and retained by Config. */
final readonly class MysqlOptionLoader
{
    public function __construct(private ConfigInterface $config)
    {
    }

    /**
     * @return MysqlConfig The unchanged Config-owned item; null selects its declared default
     *
     * @throws ContainerExceptionInterface When an item cannot be loaded or violates the MySQL contract
     */
    public function get(?string $name = null): MysqlConfig
    {
        $configuration = $this->config->get(MysqlConfig::class, $name)
            ?? throw new ConfigurationNotFoundException(
                null === $name
                    ? 'No default MySQL configuration item is declared.'
                    : sprintf('No MySQL configuration item is named "%s".', $name),
            );

        if (!$configuration instanceof MysqlConfig) {
            throw new InvalidMysqlConfigurationException('The MySQL configuration item must be a MysqlConfig.');
        }

        MysqlOptionValidator::validate($configuration);

        return $configuration;
    }
}
