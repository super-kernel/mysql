<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use BackedEnum;
use ReflectionProperty;
use SuperKernel\Mysql\Constants\ColumnType;

/**
 * Maps one entity property to its column and the conversion between their values.
 *
 * @internal
 */
final readonly class ColumnMetadata
{
    /**
     * @param class-string<BackedEnum>|null $enum        The enum class of an Enum column
     * @param bool                          $integerEnum Whether that enum is backed by integers
     */
    public function __construct(
        public ReflectionProperty $property,
        public string             $column,
        public ColumnType         $type,
        public bool               $nullable,
        public ?string            $enum = null,
        public bool               $integerEnum = false,
    )
    {
    }
}
