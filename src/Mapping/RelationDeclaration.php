<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Mapping;

use ReflectionProperty;
use SuperKernel\Orm\Constants\RelationKind;

/**
 * A relation as an entity property declares it, whose keys are resolved against the related entity when the relation
 * is first used.
 *
 * @internal
 */
final readonly class RelationDeclaration
{
    /**
     * @param class-string $target     The related entity class
     * @param string       $foreignKey The property of the side that holds the foreign key
     * @param string|null  $ownerKey   The property of the other side that the foreign key holds; null for its id
     */
    public function __construct(
        public RelationKind       $kind,
        public ReflectionProperty $property,
        public string             $target,
        public string             $foreignKey,
        public ?string            $ownerKey,
    )
    {
    }
}
