<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Relation;

use Closure;
use SuperKernel\Orm\Mapping\RelationMetadata;

/**
 * A relation to load with the entities of a query, the constraint of its query, and the relations to load with the
 * related entities in turn.
 *
 * @internal
 */
final readonly class EagerRelation
{
    /**
     * @param Closure|null                 $constraint Takes the related entities' EntityQuery and returns the one built
     * @param array<string, EagerRelation> $children   Keyed by property name
     */
    public function __construct(
        public RelationMetadata $relation,
        public ?Closure         $constraint = null,
        public array            $children = [],
    )
    {
    }
}
