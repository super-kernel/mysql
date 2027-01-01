<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query\Clause;

use InvalidArgumentException;

use function preg_match;
use function sprintf;
use function str_contains;
use function strrpos;
use function substr;
use function trim;

/**
 * Quotes the table and column names that the query builder accepts, and refuses every other text, which belongs in an
 * Expression.
 *
 * @internal
 */
final class Identifier
{
    /** The characters of an unquoted MySQL identifier, which therefore never need escaping inside backticks */
    private const string SEGMENT = '[A-Za-z0-9_$\x{80}-\x{10FFFF}]+';

    /** `column`, `table.column`, `table.*`, or `*` with an optional alias, capturing table, name, and alias */
    private const string QUALIFIED_NAME_PATTERN = '/^(?:(' . self::SEGMENT . ')\.)?(' . self::SEGMENT . '|\*)(?:\s+AS\s+(' . self::SEGMENT . '))?\z/iu';

    /** One name without a table: an alias, or a column of an insert */
    private const string NAME_PATTERN = '/^' . self::SEGMENT . '\z/u';

    /**
     * Quote `column`, `table.column`, `table.*`, or `*`, each but the stars optionally followed by `AS alias`.
     *
     * @throws InvalidArgumentException When the name is none of these
     */
    public static function quote(string $name): string
    {
        if (
            1 !== preg_match(self::QUALIFIED_NAME_PATTERN, trim($name), $parts)
            || ('*' === $parts[2] && isset($parts[3]))
        ) {
            throw new InvalidArgumentException(sprintf(
                'The query builder takes "%s" for no MySQL name; write such SQL as an Expression.',
                $name,
            ));
        }

        $quoted = '*' === $parts[2] ? '*' : '`' . $parts[2] . '`';

        if ('' !== $parts[1]) {
            $quoted = '`' . $parts[1] . '`.' . $quoted;
        }

        return isset($parts[3]) ? $quoted . ' AS `' . $parts[3] . '`' : $quoted;
    }

    /**
     * @param string      $table A table, or `schema.table`, optionally followed by `AS alias`
     * @param string|null $alias The alias, when the table names none
     *
     * @return array{string, string, string} The quoted table with its alias, the quoted table alone, and the name that
     *                                       refers to it: the alias, or the table
     *
     * @throws InvalidArgumentException When the table is no table name, or names an alias besides the given one
     */
    public static function table(string $table, ?string $alias): array
    {
        $quoted = self::quote(null === $alias ? $table : $table . ' AS ' . $alias);

        if (str_contains($quoted, '*')) {
            throw new InvalidArgumentException(sprintf('The query builder takes "%s" for no MySQL table.', $table));
        }

        // A quoted segment holds no space, so " AS " can only separate the alias.
        $position = strrpos($quoted, ' AS ');

        return false === $position
            ? [
                $quoted,
                $quoted,
                $quoted,
            ]
            : [
                $quoted,
                substr($quoted, 0, $position),
                substr($quoted, $position + 4),
            ];
    }

    /**
     * Quote one name without a table: an alias, or a column of an insert.
     *
     * @throws InvalidArgumentException When the name is no such name
     */
    public static function name(string $name): string
    {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new InvalidArgumentException(sprintf(
                'The query builder takes "%s" for no MySQL name without a table; write such SQL as an Expression.',
                $name,
            ));
        }

        return '`' . $name . '`';
    }
}
