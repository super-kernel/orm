<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Query;

use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;

/**
 * The limit and the offset of an entity query, which refuse a query that cannot be written before any statement runs,
 * so that what running the statement raises is never taken for the query's error.
 *
 * @internal
 */
final readonly class RowRange
{
    public function __construct(private ?int $limit = null, private ?int $offset = null)
    {
    }

    public function withLimit(?int $limit): self
    {
        return new self($limit, $this->offset);
    }

    public function withOffset(?int $offset): self
    {
        return new self($this->limit, $offset);
    }

    /** @throws InvalidEntityQueryException When an offset has no limit, which MySQL needs */
    public function assertReadable(): void
    {
        if (null !== $this->offset && null === $this->limit) {
            throw new InvalidEntityQueryException('A MySQL query offset needs a limit.');
        }
    }

    /**
     * @throws InvalidEntityArgumentException When the page size or number is below 1
     * @throws InvalidEntityQueryException    When the query has a limit or an offset, which pagination sets
     */
    public function assertPaginable(int $perPage, int $page): void
    {
        if (1 > $perPage || 1 > $page) {
            throw new InvalidEntityArgumentException('A page size and a page number must be at least 1.');
        }

        if (null !== $this->limit || null !== $this->offset) {
            throw new InvalidEntityQueryException(
                'paginate() limits the query itself; leave out limit() and offset().',
            );
        }
    }
}
