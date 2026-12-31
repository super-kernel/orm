<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Query;

use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Orm\Constants\RowLock;
use SuperKernel\Orm\Relation\EagerRelation;

/**
 * How an entity query reads the rows that its conditions match: their order, their range, their lock, and the
 * relations that it loads with them. The query keeps its conditions apart from this plan, so that a relation can
 * group a constraint's conditions under its own key condition and still read in the constraint's order.
 *
 * @internal
 */
final readonly class ReadPlan
{
    /**
     * @param list<array{string, string}>  $orders    Each column and its direction, in order
     * @param array<string, EagerRelation> $relations The relations to load, keyed by property name
     * @param bool                         $filtered  Whether the query has a condition
     */
    public function __construct(
        public array    $orders = [],
        public RowRange $range = new RowRange(),
        public ?RowLock $lock = null,
        public array    $relations = [],
        public bool     $filtered = false,
    )
    {
    }

    public function withOrder(string $column, string $direction): self
    {
        return new self([
            ...$this->orders,
            [
                $column,
                $direction,
            ],
        ], $this->range, $this->lock, $this->relations, $this->filtered);
    }

    public function withRange(RowRange $range): self
    {
        return new self($this->orders, $range, $this->lock, $this->relations, $this->filtered);
    }

    public function withLock(RowLock $lock): self
    {
        return new self($this->orders, $this->range, $lock, $this->relations, $this->filtered);
    }

    /** @param array<string, EagerRelation> $relations */
    public function withRelations(array $relations): self
    {
        return new self($this->orders, $this->range, $this->lock, $relations, $this->filtered);
    }

    public function withCondition(): self
    {
        return new self($this->orders, $this->range, $this->lock, $this->relations, true);
    }

    /** Order, limit, and lock the query, whose builder accepted each order when the entity query recorded it. */
    public function apply(QueryBuilder $query): QueryBuilder
    {
        foreach ($this->orders as [$column, $direction]) {
            $query = $query->orderBy($column, $direction);
        }

        $query = $this->range->apply($query);

        return match ($this->lock) {
            RowLock::Update => $query->lockForUpdate(),
            RowLock::Share  => $query->sharedLock(),
            null            => $query,
        };
    }
}
