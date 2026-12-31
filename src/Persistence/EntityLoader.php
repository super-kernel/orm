<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Persistence;

use DateTimeZone;
use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Identity\IdentityKey;
use SuperKernel\Orm\Identity\IdentityMaps;
use SuperKernel\Orm\Identity\Snapshots;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Mapping\EntityValues;
use Throwable;

use function array_key_exists;

/**
 * Turns rows into entities through the coroutine's identity map: the entity already loaded for a row is returned as it
 * is, and every other one is hydrated, snapshotted, and tracked until a rollback undoes it.
 *
 * @internal
 */
final readonly class EntityLoader
{
    public function __construct(
        private BackendInterface $backend,
        private Snapshots        $snapshots,
        private IdentityMaps     $maps,
    )
    {
    }

    /**
     * A row without all of the entity's columns gives an entity of its own, which becomes the one of its row only once
     * a write or refresh() gives it every column.
     *
     * @param list<array<string, mixed>> $rows
     * @param DateTimeZone               $timeZone The zone in which the rows' dates are read
     *
     * @return list<object> The entity of each row, in order
     *
     * @throws EntityMappingException When a row cannot be hydrated
     * @throws Throwable              When acquiring the database fails
     */
    public function load(EntityMetadata $metadata, array $rows, DateTimeZone $timeZone): array
    {
        $map = $this->maps->of($metadata->connection);
        $class = $metadata->class->getName();
        $id = $metadata->id;
        $entities = [];

        foreach ($rows as $row) {
            $key = array_key_exists($id->column, $row) && null !== $row[$id->column]
                ? IdentityKey::of(ColumnValues::toCriterion(
                    $id,
                    ColumnValues::toProperty($id, $row[$id->column], $timeZone),
                    $timeZone,
                ))
                : null;
            $mapped = null === $key ? null : $map->get($class, $key);

            if (null !== $mapped) {
                $entities[] = $mapped;

                continue;
            }

            $entity = EntityValues::hydrate($metadata, $row, $timeZone);
            $this->snapshots->take($metadata, $entity, $timeZone, $row);

            if (null !== $key && EntityValues::covers($metadata, $row)) {
                $map->put($class, $key, $entity);
            } else {
                $map->track($entity);
            }

            $entities[] = $entity;
        }

        if ([] !== $rows) {
            $this->backend->afterRollBack($metadata->connection, $map->onRollBack);
        }

        return $entities;
    }
}
