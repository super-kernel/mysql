<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Attribute;

use Attribute;

/** Marks the column property that identifies an entity's row. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Id
{
    /**
     * @param bool $generated Whether MySQL generates the value with AUTO_INCREMENT when a row is inserted without one
     */
    public function __construct(public bool $generated = true)
    {
    }
}
