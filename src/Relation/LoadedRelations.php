<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Relation;

use Closure;
use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Constants\RelationKind;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Identity\IdentityKey;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Mapping\EntityMetadataRegistry;
use SuperKernel\Orm\Mapping\RelationMetadata;
use Throwable;

/**
 * Keeps an entity's loaded BelongsTo relations true to its foreign keys: a relation writes no column, so a relation
 * whose related entity the foreign key does not name is either stale, after the key changed, or a mistake.
 *
 * @internal
 */
final readonly class LoadedRelations
{
    public function __construct(private BackendInterface $backend, private EntityMetadataRegistry $registry)
    {
    }

    /**
     * The entity is an instance of the class that the metadata describes, and the related entity of the related
     * class, so reading their properties cannot fail.
     *
     * @return list<RelationMetadata> The loaded BelongsTo relations of the entity whose related entity, or null, is
     *                                not the one that its foreign key names
     *
     * @throws EntityMappingException         When a relation's mapping is invalid
     * @throws InvalidEntityArgumentException When a column type refuses a key
     * @throws Throwable                      When acquiring the database fails
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function stale(EntityMetadata $metadata, object $entity): array
    {
        $stale = [];

        foreach ($metadata->relations as $property => $declaration) {
            if (RelationKind::BelongsTo !== $declaration->kind || !$declaration->property->isInitialized($entity)) {
                continue;
            }

            $relation = $this->registry->relation($metadata, $property);
            $target = $relation->target->class->getName();
            $related = $declaration->property->getValue($entity);
            $timeZone = $this->backend->timeZone($relation->target->connection);
            $foreign = RelationKeys::criteria($relation->localKey, $relation->remoteKey, $entity, $timeZone);
            $owner = $related instanceof $target
                ? RelationKeys::criteria($relation->remoteKey, $relation->remoteKey, $related, $timeZone)
                : null;

            if (
                (null !== $related && !$related instanceof $target)
                || (null === $foreign ? null : IdentityKey::ofTuple($foreign))
                !== (null === $owner ? null : IdentityKey::ofTuple($owner))
            ) {
                $stale[] = $relation;
            }
        }

        return $stale;
    }

    /**
     * Leave each relation uninitialized, as before it was loaded.
     *
     * @param list<RelationMetadata> $relations
     */
    public function unload(object $entity, array $relations): void
    {
        foreach ($relations as $relation) {
            // A relation may be private, so it is unset in the scope of the class that declares it.
            Closure::bind(static function (object $entity, string $property): void {
                unset($entity->{$property});
            }, null, $relation->property->getDeclaringClass()->getName())?->__invoke(
                $entity,
                $relation->property->getName(),
            );
        }
    }
}
