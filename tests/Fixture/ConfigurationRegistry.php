<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Fixture;

use SuperKernel\Contract\ConfigInterface;
use SuperKernel\Mysql\Config\MysqlConfig;

use function array_key_first;

/** Serves named MySQL items, the first of them the default, in place of a discovering registry. */
final readonly class ConfigurationRegistry implements ConfigInterface
{
    /** @param array<string, object> $items Items keyed by name */
    public function __construct(private array $items)
    {
    }

    public function has(string $interface, ?string $name = null): bool
    {
        return MysqlConfig::class === $interface && (null === $name ? [] !== $this->items : isset($this->items[$name]));
    }

    public function get(string $interface, ?string $name = null): ?object
    {
        if (MysqlConfig::class !== $interface) {
            return null;
        }

        return null === $name ? $this->items[array_key_first($this->items)] ?? null : $this->items[$name] ?? null;
    }
}
