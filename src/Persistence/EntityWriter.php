<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Persistence;

use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Event\EntityDeleted;
use SuperKernel\Orm\Event\EntityDeleting;
use SuperKernel\Orm\Event\EntityInserted;
use SuperKernel\Orm\Event\EntityInserting;
use SuperKernel\Orm\Event\EntityUpdated;
use SuperKernel\Orm\Event\EntityUpdating;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\OperationVetoedException;
use SuperKernel\Orm\Identity\Changes;
use SuperKernel\Orm\Identity\IdentityKey;
use SuperKernel\Orm\Identity\IdentityMaps;
use SuperKernel\Orm\Identity\Snapshots;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Mapping\EntityValues;
use SuperKernel\Orm\Relation\LoadedRelations;
use Throwable;

use function array_key_exists;
use function sprintf;

/**
 * Writes an entity's row at once, keeps its snapshot, and makes it the coroutine's entity of that row once it holds
 * every column as read or written. A relation writes no column: a write that changes a foreign key leaves a loaded
 * BelongsTo that the key no longer names uninitialized, and a write that leaves the key unchanged refuses such a
 * relation. Each write dispatches its entity events: the vetoable one before it checks and writes the entity, and the
 * other once its statement is committed.
 *
 * @internal
 */
final readonly class EntityWriter
{
    public function __construct(
        private BackendInterface $backend,
        private Snapshots        $snapshots,
        private IdentityMaps     $maps,
        private LoadedRelations  $relations,
        private LifecycleEvents  $events,
    )
    {
    }

    /**
     * Insert the entity's row, after setting its CreatedAt and UpdatedAt columns when they hold no date. When its
     * generated id is null or not initialized, MySQL generates it with AUTO_INCREMENT and the entity receives it. The
     * entity is an instance of the class that the metadata describes, so reading its properties cannot fail.
     *
     * EntityInserting is dispatched first, so that the insert checks and writes the entity as its listeners left it,
     * and EntityInserted once the row is committed.
     *
     * @throws OperationVetoedException       When a listener vetoed the insert
     * @throws EntityMappingException         When a property is not initialized, a readonly generated id is already
     *                                        set, or MySQL generated no AUTO_INCREMENT value for a generated id, after
     *                                        the row is inserted
     * @throws InvalidEntityArgumentException When a column type refuses a foreign key
     * @throws Throwable                      When a listener, acquiring the database, or running the statement fails
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function insert(EntityMetadata $metadata, object $entity): void
    {
        $this->events->before(new EntityInserting($entity), 'insert');
        $class = $metadata->class->getName();
        $property = $metadata->id->property;
        $generate = $metadata->generated && null === EntityValues::identifier($metadata, $entity);

        // A readonly id that holds null cannot receive the generated value, and the row would exist all the same.
        if ($generate && $property->isReadOnly() && $property->isInitialized($entity)) {
            throw new EntityMappingException(sprintf(
                '%s::$%s is a readonly generated id that already holds null; leave it uninitialized until insert().',
                $class,
                $property->getName(),
            ));
        }

        // Refuse an uninitialized property before borrowing a database; the timestamps are set below.
        foreach ($metadata->columns as $column) {
            if (
                !$column->property->isInitialized($entity)
                && !($generate && $column === $metadata->id)
                && $column !== $metadata->createdAt
                && $column !== $metadata->updatedAt
            ) {
                throw new EntityMappingException(sprintf(
                    '%s::$%s must be initialized before its row is written.',
                    $class,
                    $column->property->getName(),
                ));
            }
        }

        $connection = $metadata->connection;
        $timeZone = $this->backend->timeZone($connection);
        $now = null;

        foreach ([
            $metadata->createdAt,
            $metadata->updatedAt,
        ] as $timestamp) {
            if (
                null !== $timestamp
                && (!$timestamp->property->isInitialized($entity) || null === $timestamp->property->getValue($entity))
            ) {
                $timestamp->property->setValue($entity, $now ??= Timestamp::now($timeZone));
            }
        }

        $values = EntityValues::extract($metadata, $entity, !$generate, $timeZone);
        $stale = $this->relations->stale($metadata, $entity);
        $table = $this->backend->table($connection, $metadata->table);

        if ($generate) {
            // An insert names at least one column, and NULL lets AUTO_INCREMENT generate the id.
            $id = $table->insertGetId([] === $values ? [
                $metadata->id->column => null,
            ] : $values);

            if ('0' === $id) {
                throw new EntityMappingException(sprintf(
                    'MySQL generated no AUTO_INCREMENT value for the %s row; an id without AUTO_INCREMENT needs'
                    . ' #[Id(generated: false)] and a value before insert().',
                    $class,
                ));
            }

            $property->setValue($entity, ColumnValues::toProperty($metadata->id, $id, $timeZone));
        } else {
            $table->insert($values);
        }

        $this->snapshots->take($metadata, $entity, $timeZone);
        $map = $this->maps->of($connection);
        $key = IdentityKey::of(ColumnValues::toCriterion(
            $metadata->id,
            EntityValues::identifier($metadata, $entity),
            $timeZone,
        ));

        // An entity that does not hold its whole row, as one read without all its columns, stays apart from it.
        if (null === $key || !$this->snapshots->covers($metadata, $entity)) {
            $map->track($entity);
        } else {
            $map->put($class, $key, $entity);
        }

        $this->backend->afterRollBack($connection, $map->onRollBack);
        $this->relations->unload($entity, $stale);
        $this->events->after($connection, new EntityInserted($entity));
    }

    /**
     * Update the columns of the entity's row, found by its id, that changed since it was read or written, and every
     * column of an entity without a snapshot. When another column changes, the UpdatedAt column is set unless it
     * changed too. Nothing changed, no statement runs.
     *
     * Once the update found columns to write, EntityUpdating is dispatched, and the columns are found again when it
     * was, so that the update writes the entity as its listeners left it; EntityUpdated follows once the row is
     * committed. An update that writes nothing dispatches neither.
     *
     * @throws OperationVetoedException       When a listener vetoed the update
     * @throws EntityMappingException         When the entity has no id, or a property that must be written is not
     *                                        initialized
     * @throws InvalidEntityArgumentException When a loaded BelongsTo holds what its unchanged foreign key does not
     *                                        name, or a column type refuses a foreign key
     * @throws Throwable                      When a listener, acquiring the database, or running the statement fails
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function update(EntityMetadata $metadata, object $entity): void
    {
        $class = $metadata->class->getName();
        $id = EntityValues::identifier($metadata, $entity) ?? throw new EntityMappingException(sprintf(
            'The %s to update has no id.',
            $class,
        ));
        $connection = $metadata->connection;
        $timeZone = $this->backend->timeZone($connection);
        $snapshot = $this->snapshots->get($entity);
        $values = null === $snapshot
            ? EntityValues::extract($metadata, $entity, false, $timeZone)
            : Changes::of($metadata, $entity, $snapshot, $timeZone);

        if (
            [] !== $values
            && $this->events->before(
                new EntityUpdating($entity, EntityValues::properties($metadata, $values)),
                'update',
            )
        ) {
            $values = null === $snapshot
                ? EntityValues::extract($metadata, $entity, false, $timeZone)
                : Changes::of($metadata, $entity, $snapshot, $timeZone);
        }

        $stale = $this->relations->stale($metadata, $entity);

        foreach ($stale as $relation) {
            foreach ($relation->localKey as $column) {
                if (!array_key_exists($column->column, $values)) {
                    throw new InvalidEntityArgumentException(sprintf(
                        '%s::$%s holds a related entity, or null, that %s::$%s does not name; a relation writes no'
                        . ' column, so set the foreign key to change it.',
                        $class,
                        $relation->property->getName(),
                        $class,
                        $column->property->getName(),
                    ));
                }
            }
        }

        if ([] === $values) {
            return;
        }

        $updatedAt = $metadata->updatedAt;

        if (null !== $updatedAt && (null === $snapshot || !array_key_exists($updatedAt->column, $values))) {
            $now = Timestamp::now($timeZone);
            $updatedAt->property->setValue($entity, $now);
            $values[$updatedAt->column] = $now;
        }

        $criterion = ColumnValues::toCriterion($metadata->id, $id, $timeZone);
        $this->backend->table($connection, $metadata->table)->where($metadata->id->column, $criterion)->update($values);

        if (null === $snapshot) {
            $this->snapshots->take($metadata, $entity, $timeZone);
        } else {
            $this->snapshots->written($entity, $values, $timeZone);
        }

        $map = $this->maps->of($connection);
        $key = IdentityKey::of($criterion);

        // An entity that does not hold its whole row, as one read without all its columns, stays apart from it.
        if (null === $key || !$this->snapshots->covers($metadata, $entity)) {
            $map->track($entity);
        } else {
            $map->put($class, $key, $entity);
        }

        $this->backend->afterRollBack($connection, $map->onRollBack);
        $this->relations->unload($entity, $stale);
        $this->events->after($connection, new EntityUpdated($entity, EntityValues::properties($metadata, $values)));
    }

    /**
     * Delete the entity's row, found by its id, and forget the entity. EntityDeleting is dispatched before the
     * statement, and EntityDeleted once the delete is committed.
     *
     * @throws OperationVetoedException When a listener vetoed the delete
     * @throws EntityMappingException   When the entity has no id
     * @throws Throwable                When a listener, acquiring the database, or running the statement fails
     */
    public function delete(EntityMetadata $metadata, object $entity): void
    {
        $id = EntityValues::identifier($metadata, $entity) ?? throw new EntityMappingException(sprintf(
            'The %s to delete has no id.',
            $metadata->class->getName(),
        ));
        $this->events->before(new EntityDeleting($entity), 'delete');
        $connection = $metadata->connection;
        $criterion = ColumnValues::toCriterion($metadata->id, $id, $this->backend->timeZone($connection));
        $this->backend->table($connection, $metadata->table)->where($metadata->id->column, $criterion)->delete();
        $key = IdentityKey::of($criterion);
        $map = $this->maps->of($connection);
        $map->remove($entity);

        if (null !== $key) {
            $map->forget($metadata->class->getName(), $key);
        }

        $this->snapshots->forget($entity);
        $this->events->after($connection, new EntityDeleted($entity));
    }
}
