<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use SuperKernel\Mysql\Constants\ColumnType;
use SuperKernel\Mysql\Exception\EntityMappingException;
use ValueError;

use function get_debug_type;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function sprintf;
use function str_pad;

use const JSON_BIGINT_AS_STRING;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Converts between what MySQL returns for a column, what its entity property holds, and what a criterion compares.
 *
 * @internal
 */
final class ColumnValues
{
    /**
     * The is_string() check keeps the integer cast away from values that cannot be cast, and the arm that refuses a
     * missing enum class narrows it for the arms after it.
     *
     * @param DateTimeZone $timeZone The zone in which MySQL's date and time text is read
     *
     * @throws EntityMappingException When the property cannot hold the column's value
     *
     * @noinspection PhpConditionCheckedByNextConditionInspection
     * @noinspection PhpDuplicateMatchArmBodyInspection
     */
    public static function toProperty(ColumnMetadata $column, mixed $value, DateTimeZone $timeZone): mixed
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
                ColumnType::Float   => is_numeric($value) && is_finite((float) $value)
                    ? (float) $value
                    : throw ConversionFailure::of($column),
                ColumnType::String => match (true) {
                    is_string($value) => $value,
                    is_int($value)    => (string) $value,
                    default           => throw ConversionFailure::of($column),
                },
                ColumnType::Boolean => match ($value) {
                    1, '1'  => true,
                    0, '0'  => false,
                    default => throw ConversionFailure::of($column),
                },
                ColumnType::DateTime => self::date($column, $value, $timeZone),
                ColumnType::Enum     => match (true) {
                    null === $column->enum                     => throw ConversionFailure::of($column),
                    $column->integerEnum && null !== $integer  => $column->enum::from($integer),
                    !$column->integerEnum && is_string($value) => $column->enum::from($value),
                    default                                    => throw ConversionFailure::of($column),
                },
                ColumnType::Json => self::json($column, $value),
            };
        } catch (JsonException|ValueError $exception) {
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

    /**
     * Check a non-null criterion against its column's type, converting only where that is exact, so that MySQL never
     * converts it before comparing, as it would compare text with the number 0 as a number. The is_string() check
     * keeps the integer cast away from values that cannot be cast, such as objects, and the arm that refuses a missing
     * enum class narrows it for the arms after it.
     *
     * @return mixed The value to bind
     *
     * @throws InvalidArgumentException When the value does not suit the column
     *
     * @noinspection PhpConditionCheckedByNextConditionInspection
     * @noinspection PhpDuplicateMatchArmBodyInspection
     */
    public static function toCriterion(ColumnMetadata $column, mixed $value): mixed
    {
        $criterion = match ($column->type) {
            ColumnType::Integer => match (true) {
                is_int($value)                                        => $value,
                is_string($value) && (string) (int) $value === $value => (int) $value,
                default                                               => null,
            },
            ColumnType::Float    => is_int($value) || (is_float($value) && is_finite($value)) ? $value : null,
            ColumnType::String   => is_string($value) || is_int($value) ? (string) $value : null,
            ColumnType::Boolean  => is_bool($value) ? $value : null,
            ColumnType::DateTime => $value instanceof DateTimeInterface ? $value : null,
            ColumnType::Enum     => match (true) {
                null === $column->enum                                      => null,
                $value instanceof $column->enum                             => $value,
                ($column->integerEnum ? is_int($value) : is_string($value)) => $column->enum::tryFrom($value),
                default                                                     => null,
            },
            ColumnType::Json => null,
        };

        return $criterion ?? throw new InvalidArgumentException(sprintf(
            'The criterion for %s::$%s must be %s; %s was given.',
            $column->property->class,
            $column->property->name,
            match ($column->type) {
                ColumnType::Integer  => 'an int or its digits',
                ColumnType::Float    => 'an int or a finite float',
                ColumnType::String   => 'a string or an int',
                ColumnType::Boolean  => 'a bool',
                ColumnType::DateTime => 'a DateTimeInterface',
                ColumnType::Enum     => 'a case of ' . $column->enum . ' or its value',
                ColumnType::Json     => 'no JSON value',
            },
            get_debug_type($value),
        ));
    }

    /**
     * Read MySQL's DATE, DATETIME, or TIMESTAMP text in the given zone, refusing text that names no such moment there,
     * such as February 30 or a time that a daylight saving change skips.
     *
     * @throws EntityMappingException When the value is no such date and time
     */
    private static function date(ColumnMetadata $column, mixed $value, DateTimeZone $timeZone): DateTimeImmutable
    {
        // MySQL writes DATE as Y-m-d, and DATETIME and TIMESTAMP as Y-m-d H:i:s with up to six fraction digits.
        $pattern = '/^(\d{4}-\d{2}-\d{2})(?: (\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?)?\z/';

        if (!is_string($value) || 1 !== preg_match($pattern, $value, $parts)) {
            throw ConversionFailure::of($column);
        }

        $text = $parts[1] . ' ' . ($parts[2] ?? '00:00:00') . '.' . str_pad($parts[3] ?? '', 6, '0');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $text, $timeZone);

        return false !== $date && $text === $date->format('Y-m-d H:i:s.u')
            ? $date
            : throw ConversionFailure::of($column);
    }

    /**
     * Decode a JSON object or array, refusing an integer beyond PHP's range, which would decode as an imprecise float.
     *
     * @return array<array-key, mixed>
     *
     * @throws JsonException          When the text is no JSON
     * @throws EntityMappingException When the value is no JSON object or array, or holds such an integer
     */
    private static function json(ColumnMetadata $column, mixed $value): array
    {
        if (!is_string($value)) {
            throw ConversionFailure::of($column);
        }

        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

        return is_array(
            $decoded,
        ) && $decoded === json_decode($value, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)
            ? $decoded
            : throw ConversionFailure::of($column);
    }
}
