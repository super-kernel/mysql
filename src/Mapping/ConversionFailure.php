<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use SuperKernel\Mysql\Exception\EntityMappingException;
use Throwable;

use function sprintf;

/**
 * Describes a column value that its entity property cannot take.
 *
 * @internal
 */
final class ConversionFailure
{
    public static function of(ColumnMetadata $column, ?Throwable $previous = null): EntityMappingException
    {
        return new EntityMappingException(sprintf(
            'The value of column %s cannot be assigned to %s::$%s.',
            $column->column,
            $column->property->class,
            $column->property->name,
        ), 0, $previous);
    }
}
