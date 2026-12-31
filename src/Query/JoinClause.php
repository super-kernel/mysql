<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query;

use InvalidArgumentException;
use SuperKernel\Mysql\Query\Clause\Condition;
use SuperKernel\Mysql\Query\Clause\ConditionList;

use function func_num_args;

/**
 * The condition of a join, built in the callback of a join method: columns compared with on() and orOn(), and values
 * compared with where() and orWhere(). Every method returns a new clause, which the callback returns.
 */
final readonly class JoinClause
{
    /**
     * @internal a join method of QueryBuilder passes a new clause to its callback
     *
     * @param list<array{string, Expression}> $conditions Each condition after AND or OR
     */
    public function __construct(private array $conditions = [])
    {
    }

    /** @throws InvalidArgumentException When a column or the operator is not accepted */
    public function on(string|Expression $first, string $operator, string|Expression $second): self
    {
        return new self([
            ...$this->conditions,
            [
                'AND',
                Condition::columns($first, $operator, $second),
            ],
        ]);
    }

    /** @throws InvalidArgumentException When a column or the operator is not accepted */
    public function orOn(string|Expression $first, string $operator, string|Expression $second): self
    {
        return new self([
            ...$this->conditions,
            [
                'OR',
                Condition::columns($first, $operator, $second),
            ],
        ]);
    }

    /**
     * Compare a column with a bound value: where('state', 'open'), or with an operator, where('total', '>', 10).
     *
     * @throws InvalidArgumentException When the column, the operator, or the value is not accepted
     */
    public function where(string|Expression $column, mixed $operator, mixed $value = null): self
    {
        return new self([
            ...$this->conditions,
            [
                'AND',
                Condition::compare($column, $operator, $value, 3 === func_num_args()),
            ],
        ]);
    }

    /**
     * Compare a column with a bound value after OR.
     *
     * @throws InvalidArgumentException When the column, the operator, or the value is not accepted
     */
    public function orWhere(string|Expression $column, mixed $operator, mixed $value = null): self
    {
        return new self([
            ...$this->conditions,
            [
                'OR',
                Condition::compare($column, $operator, $value, 3 === func_num_args()),
            ],
        ]);
    }

    /** @return string The condition's SQL, empty while it has none */
    public function toSql(): string
    {
        return [] === $this->conditions ? '' : ConditionList::of($this->conditions)->sql;
    }

    /** @return list<mixed> The values of the condition's placeholders, in order */
    public function bindings(): array
    {
        return [] === $this->conditions ? [] : ConditionList::of($this->conditions)->bindings;
    }
}
