<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Attribute;

use Attribute;
use InvalidArgumentException;

use function str_contains;

/** Maps an entity property to a column of its table. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    /**
     * @param string|null $name The column name; null uses the property name
     *
     * @throws InvalidArgumentException When a given name is empty or contains a NUL byte
     */
    public function __construct(public ?string $name = null)
    {
        if (null !== $name && ('' === $name || str_contains($name, "\0"))) {
            throw new InvalidArgumentException('Column name must be non-empty and contain no NUL bytes when provided.');
        }
    }
}
