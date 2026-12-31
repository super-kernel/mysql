<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Query;

use InvalidArgumentException;

use function intdiv;
use function max;

/** One page of a query's rows, with the number of all its rows; it knows nothing of URLs or requests. */
final readonly class Page
{
    /**
     * @param list<array<string, mixed>> $items   The rows of the page
     * @param int                        $total   The number of rows on all pages
     * @param int                        $perPage The number of rows a page holds
     * @param int                        $page    The page's number, from 1
     *
     * @throws InvalidArgumentException When the total is negative, or the page size or number below 1
     */
    public function __construct(
        public array $items,
        public int   $total,
        public int   $perPage,
        public int   $page,
    )
    {
        if (0 > $total || 1 > $perPage || 1 > $page) {
            throw new InvalidArgumentException(
                'A page needs a total of at least 0, and a page size and number of at least 1.',
            );
        }
    }

    /** @return int The number of the last page, 1 when there is no row */
    public function lastPage(): int
    {
        return max(1, intdiv($this->total + $this->perPage - 1, $this->perPage));
    }
}
