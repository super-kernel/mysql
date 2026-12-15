<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use DateMalformedStringException;
use DateTimeImmutable;
use JsonException;
use SuperKernel\Mysql\Constants\ColumnType;
use SuperKernel\Mysql\Exception\EntityMappingException;
use ValueError;

use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;
use function var_export;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Converts between what MySQL returns for a column and what its entity property holds.
 *
 * @internal
 */
final class ColumnValues
{
    /** @throws EntityMappingException When the property cannot hold the column's value */
    public static function toProperty(ColumnMetadata $column, mixed $value): mixed
    {
        if (null === $value) {
            return $column->nullable ? null : throw ConversionFailure::of($column);
        }

        // MySQL returns integer columns as int, but DECIMAL columns and some expressions as text.
        $integer = match (true) {
            is_int($value)                                        => $value,
            is_string($value) && (string) (int) $value === $value => (int) $value,
            default                                               => null,
        };

        try {
            return match ($column->type) {
                ColumnType::Integer => $integer ?? throw ConversionFailure::of($column),
                ColumnType::Float   => is_numeric($value) ? (float) $value : throw ConversionFailure::of($column),
                // A string cast keeps 14 significant digits of a float; var_export() writes its shortest exact decimal.
                ColumnType::String => match (true) {
                    is_string($value) => $value,
                    is_int($value)    => (string) $value,
                    is_float($value)  => var_export($value, true),
                    default           => throw ConversionFailure::of($column),
                },
                ColumnType::Boolean => match ($value) {
                    1, '1'  => true,
                    0, '0'  => false,
                    default => throw ConversionFailure::of($column),
                },
                ColumnType::DateTime => is_string($value)
                    ? new DateTimeImmutable($value)
                    : throw ConversionFailure::of($column),
                ColumnType::Enum => match (true) {
                    null === $column->enum                     => throw ConversionFailure::of($column),
                    $column->integerEnum && null !== $integer  => $column->enum::from($integer),
                    !$column->integerEnum && is_string($value) => $column->enum::from($value),
                    default                                    => throw ConversionFailure::of($column),
                },
                ColumnType::Json => is_string($value)
                    && is_array($decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR))
                    ? $decoded
                    : throw ConversionFailure::of($column),
            };
        } catch (DateMalformedStringException|JsonException|ValueError $exception) {
            throw ConversionFailure::of($column, $exception);
        }
    }

    /**
     * Encode an array for a JSON column; pass every other value on, which the statement bindings convert.
     *
     * @throws EntityMappingException When an array cannot be encoded as JSON
     */
    public static function toDatabase(ColumnMetadata $column, mixed $value): mixed
    {
        if (null === $value || ColumnType::Json !== $column->type) {
            return $value;
        }

        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            throw new EntityMappingException(sprintf(
                'The value of %s::$%s cannot be encoded as JSON for column %s.',
                $column->property->class,
                $column->property->name,
                $column->column,
            ), 0, $exception);
        }
    }
}
