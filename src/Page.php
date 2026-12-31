<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use SuperKernel\Orm\Exception\InvalidEntityArgumentException;

use function intdiv;
use function max;

/**
 * One page of a query's entities, with the number of all its entities; it knows nothing of URLs or requests.
 *
 * @template T of object
 */
final readonly class Page
{
    /**
     * @param list<T> $items   The entities of the page
     * @param int     $total   The number of entities on all pages
     * @param int     $perPage The number of entities a page holds
     * @param int     $page    The page's number, from 1
     *
     * @throws InvalidEntityArgumentException When the total is negative, or the page size or number below 1
     */
    public function __construct(
        public array $items,
        public int   $total,
        public int   $perPage,
        public int   $page,
    )
    {
        if (0 > $total || 1 > $perPage || 1 > $page) {
            throw new InvalidEntityArgumentException(
                'A page needs a total of at least 0, and a page size and number of at least 1.',
            );
        }
    }

    /** @return int The number of the last page, 1 when there is no entity */
    public function lastPage(): int
    {
        return max(1, intdiv($this->total + $this->perPage - 1, $this->perPage));
    }
}
