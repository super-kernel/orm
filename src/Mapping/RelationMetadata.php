<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Mapping;

use ReflectionProperty;
use SuperKernel\Orm\Constants\RelationKind;

/**
 * A resolved relation: the property that holds it, the related entity, and the columns that join the two sides.
 *
 * Every key is a list of columns, which pair up in order, so that a key of several columns needs no other shape; until
 * composite keys come, each list holds one column.
 *
 * @internal
 */
final readonly class RelationMetadata
{
    /**
     * @param list<ColumnMetadata> $localKey  The key columns of the declaring entity: its foreign key for BelongsTo,
     *                                        the key that the related entities' foreign key holds otherwise
     * @param list<ColumnMetadata> $remoteKey The key columns of the related entity that pair with them
     */
    public function __construct(
        public RelationKind       $kind,
        public ReflectionProperty $property,
        public EntityMetadata     $target,
        public array              $localKey,
        public array              $remoteKey,
    )
    {
    }
}
