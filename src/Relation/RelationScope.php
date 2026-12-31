<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Relation;

use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Query\ReadPlan;

/**
 * What a relation constraint's entity query gives the relation loader: the entity class that it reads, its
 * conditions, and the plan that orders, locks, and loads relations of the related entities.
 *
 * @internal
 */
final readonly class RelationScope
{
    /**
     * @param QueryBuilder|null $conditions The table's query with the constraint's conditions, or null when it has none
     */
    public function __construct(
        public EntityMetadata $metadata,
        public ?QueryBuilder  $conditions,
        public ReadPlan       $plan,
    )
    {
    }
}
