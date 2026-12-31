<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query;

use InvalidArgumentException;

use function array_is_list;

/**
 * SQL text that the query builder writes as it is, with the values of its ? placeholders. It is the only way to put SQL
 * text into a query, so keep values out of the text and in the bindings.
 */
final readonly class Expression
{
    /** @var list<mixed> The values of the text's ? placeholders, in order */
    public array $bindings;

    /**
     * @param string                  $sql      SQL text whose values are ? placeholders, since the builder binds its
     *                                          values by position
     * @param array<array-key, mixed> $bindings The values of the placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function __construct(public string $sql, array $bindings = [])
    {
        if (!array_is_list($bindings)) {
            throw new InvalidArgumentException(
                'The bindings of a MySQL expression must be a list for its ? placeholders.',
            );
        }

        $this->bindings = $bindings;
    }

    /**
     * @param array<array-key, mixed> $bindings The values of the text's ? placeholders, in order
     *
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public static function raw(string $sql, array $bindings = []): self
    {
        return new self($sql, $bindings);
    }
}
