<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SuperKernel\Attribute\Provider;
use SuperKernel\Contract\ReflectorInterface;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use SuperKernel\Orm\Exception\OperationVetoedException;
use SuperKernel\Orm\Identity\Changes;
use SuperKernel\Orm\Identity\IdentityKey;
use SuperKernel\Orm\Identity\IdentityMaps;
use SuperKernel\Orm\Identity\Snapshots;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\Criteria;
use SuperKernel\Orm\Mapping\EntityMetadataRegistry;
use SuperKernel\Orm\Mapping\EntityValues;
use SuperKernel\Orm\Persistence\EntityLoader;
use SuperKernel\Orm\Persistence\EntityWriter;
use SuperKernel\Orm\Persistence\LifecycleEvents;
use SuperKernel\Orm\Relation\LoadedRelations;
use SuperKernel\Orm\Relation\RelationLoader;
use Throwable;

use function array_values;
use function is_array;
use function is_string;
use function sprintf;
use function strtoupper;

/**
 * Reads and writes entities: classes mapped to a table with Table, Column, and Id attributes.
 *
 * Every operation uses the current coroutine's Database of the entity's configuration item, so it takes part in the
 * transaction that is active there. Criteria are values keyed by property name: a value matches with =, null with
 * IS NULL, and a list with IN; each value must suit its column, as an int an integer column, so that MySQL compares
 * without converting. Orders are ASC or DESC keyed by property name.
 *
 * Within a coroutine each row of an item is one object: find(), findBy(), query(), and entity queries return the
 * entity already read or written for a row as it is, without overwriting it, and refresh() re-reads it. A child
 * coroutine has its own. Writes run at once. update() and save() write only the columns that changed since the entity
 * was read or written. A rollback of the item's transaction forgets the coroutine's entities of that item and makes
 * their next update write every column that was read.
 *
 * Relations load eagerly, when an entity query's with() or load() asks for them: until then a relation property is
 * uninitialized, and no property access runs a statement. A relation writes no column; its foreign key property does.
 *
 * An entity that extends Model reaches these operations through static methods of its class and methods of its own,
 * which call this entity manager, so both ways share its entities, snapshots, relations, events, and exceptions.
 *
 * When the container that creates the entity manager provides a PSR-14 Psr\EventDispatcher\EventDispatcherInterface,
 * as super-kernel/event-dispatcher does, inserts, updates, and deletes dispatch the events of SuperKernel\Orm\Event:
 * EntityInserting, EntityUpdating, and EntityDeleting before the statement, which a listener may veto, and
 * EntityInserted, EntityUpdated, and EntityDeleted once it is committed, never after a rollback. Without one they
 * dispatch nothing. withoutEvents() switches them off for a callback.
 *
 * Dates are read in the zone of the entity's Database. A JSON column maps to an array, so an empty JSON object, or one
 * whose keys are consecutive integers from 0, reads as a list, and an integer beyond PHP's range is refused.
 */
#[Provider(EntityManager::class)]
final readonly class EntityManager
{
    private EntityMetadataRegistry $metadata;

    private Snapshots $snapshots;

    private IdentityMaps $maps;

    private EntityLoader $loader;

    private EntityWriter $writer;

    private RelationLoader $relations;

    private LoadedRelations $loaded;

    private LifecycleEvents $events;

    /**
     * @internal The container creates the entity manager with its database backend, and with its event dispatcher
     *           when it provides one
     */
    public function __construct(
        private BackendInterface  $backend,
        ReflectorInterface        $reflector,
        ContainerInterface        $container,
        ?EventDispatcherInterface $events = null,
    )
    {
        $this->metadata = new EntityMetadataRegistry($reflector, $container);
        $this->snapshots = new Snapshots();
        $this->maps = new IdentityMaps($this->snapshots);
        $this->loader = new EntityLoader($backend, $this->snapshots, $this->maps);
        $this->loaded = new LoadedRelations($backend, $this->metadata);
        $this->events = new LifecycleEvents($backend, $events);
        $this->writer = new EntityWriter($backend, $this->snapshots, $this->maps, $this->loaded, $this->events);
        $this->relations = new RelationLoader($backend, $this->loader, $this->metadata);
    }

    /**
     * Return the coroutine's entity of the row when one was read or written, without a statement, and read it
     * otherwise.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null The entity whose id is the given one, or null when there is none
     *
     * @throws EntityMappingException         When the class is not a valid entity or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the id does not suit the id column
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function find(string $class, int|string $id): ?object
    {
        $metadata = $this->metadata->get($class);
        $connection = $metadata->connection;
        $timeZone = $this->backend->timeZone($connection);
        $criterion = ColumnValues::toCriterion($metadata->id, $id, $timeZone);
        $key = IdentityKey::of($criterion);
        /** @var T|null $entity */
        $entity = null === $key ? null : $this->maps->of($connection)->get($class, $key);

        if (null !== $entity) {
            return $entity;
        }

        $row = $this->backend
            ->table($connection, $metadata->table)
            ->select(...$metadata->columnNames())
            ->where($metadata->id->column, $criterion)
            ->first();

        /* @var T|null */
        return null === $row ? null : $this->loader->load($metadata, [
            $row,
        ], $timeZone)[0];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T The entity whose id is the given one
     *
     * @throws EntityNotFoundException        When there is none
     * @throws EntityMappingException         When the class is not a valid entity or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the id does not suit the id column
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function findOrFail(string $class, int|string $id): object
    {
        return $this->find($class, $id) ?? throw new EntityNotFoundException(sprintf(
            'No %s has the id %s.',
            $class,
            is_string($id) ? '"' . $id . '"' : $id,
        ));
    }

    /**
     * @template T of object
     *
     * @param class-string<T>       $class
     * @param array<string, mixed>  $criteria
     * @param array<string, string> $orderBy
     *
     * @return T|null The first matching entity, or null when none matches
     *
     * @throws EntityMappingException         When the class is not a valid entity, a criterion names no column, or a
     *                                        row cannot be hydrated
     * @throws InvalidEntityArgumentException When a criterion does not suit its column, or an order direction is
     *                                        invalid
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function findOneBy(string $class, array $criteria, array $orderBy = []): ?object
    {
        return $this->findBy($class, $criteria, $orderBy, 1)[0] ?? null;
    }

    /**
     * PHP stores a numeric string key as an int, so each order key is cast back to the name that was given, which then
     * names no property.
     *
     * @template T of object
     *
     * @param class-string<T>       $class
     * @param array<string, mixed>  $criteria
     * @param array<string, string> $orderBy
     *
     * @return list<T> Every matching entity
     *
     * @throws EntityMappingException         When the class is not a valid entity, a criterion names no column, or a
     *                                        row cannot be hydrated
     * @throws InvalidEntityArgumentException When a criterion does not suit its column, or an order direction, the
     *                                        limit, or the offset is invalid
     * @throws Throwable                      When acquiring the database or running the query fails
     *
     * @noinspection PhpCastIsUnnecessaryInspection
     */
    public function findBy(
        string $class,
        array  $criteria = [],
        array  $orderBy = [],
        ?int   $limit = null,
        ?int   $offset = null,
    ): array
    {
        $metadata = $this->metadata->get($class);
        $orders = [];

        foreach ($orderBy as $property => $direction) {
            $direction = strtoupper($direction);

            if ('ASC' !== $direction && 'DESC' !== $direction) {
                throw new InvalidEntityArgumentException('An order direction must be ASC or DESC.');
            }

            $orders[$metadata->column((string) $property)->column] = $direction;
        }

        if (null !== $limit && 0 > $limit) {
            throw new InvalidEntityArgumentException('A limit must not be negative.');
        }

        if (null !== $offset && (null === $limit || 0 > $offset)) {
            throw new InvalidEntityArgumentException('An offset needs a limit and must not be negative.');
        }

        $timeZone = $this->backend->timeZone($metadata->connection);
        $query = Criteria::apply(
            $metadata,
            $this->backend->table($metadata->connection, $metadata->table)->select(...$metadata->columnNames()),
            $criteria,
            $timeZone,
        );

        foreach ($orders as $column => $direction) {
            $query = $query->orderBy((string) $column, $direction);
        }

        /* @var list<T> */
        return $this->loader->load($metadata, $query->limit($limit)->offset($offset)->get(), $timeZone);
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $criteria
     *
     * @return int The number of matching rows
     *
     * @throws EntityMappingException         When the class is not a valid entity or a criterion names no column
     * @throws InvalidEntityArgumentException When a criterion does not suit its column
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function count(string $class, array $criteria = []): int
    {
        $metadata = $this->metadata->get($class);

        return Criteria::apply(
            $metadata,
            $this->backend->table($metadata->connection, $metadata->table),
            $criteria,
            $this->backend->timeZone($metadata->connection),
        )->count();
    }

    /**
     * Run the callback in a transaction of the class's configuration item, on the coroutine's database of that item,
     * or in a savepoint when a transaction is active there: commit when it returns, roll back when it throws, and let
     * its failure pass unchanged. Entity operations of the item inside the callback take part in it, and a rollback
     * forgets the entities that they read or wrote, as every rollback does.
     *
     * @template R
     *
     * @param class-string  $class
     * @param callable(): R $callback
     *
     * @return R The callback's result
     *
     * @throws EntityMappingException When the class is not a valid entity, before any transaction begins
     * @throws Throwable              When acquiring the database, the callback, beginning the transaction, or the
     *                                commit fails, each passing unchanged, such as super-kernel/mysql's
     *                                LogicException for a callback that ends a transaction it did not begin
     */
    public function transaction(string $class, callable $callback): mixed
    {
        return $this->backend->transaction($this->metadata->get($class)->connection, $callback);
    }

    /**
     * Run the callback with the entity events of this entity manager switched off in the coroutine: the inserts,
     * updates, and deletes that it runs dispatch no event, neither before their statement nor after their commit, also
     * when their transaction commits after the callback. A write outside the callback whose transaction commits inside
     * it still dispatches its event, and so does a coroutine that the callback starts, which has a context of its own.
     * The switch is on again when the callback returns or throws, unless an enclosing call switched it off.
     *
     * @template R
     *
     * @param callable(): R $callback
     *
     * @return R The callback's result
     *
     * @throws Throwable When the callback fails, which passes unchanged
     */
    public function withoutEvents(callable $callback): mixed
    {
        return $this->events->withoutEvents($callback);
    }

    /**
     * Run SQL on the entity's database and turn each row into an entity. A row whose entity was already read or
     * written in the coroutine gives that entity unchanged. Columns that the class maps are set; properties whose
     * column the row lacks keep their default or stay uninitialized, and such an entity's update writes only the
     * columns that change.
     *
     * @template T of object
     *
     * @param class-string<T>         $class
     * @param array<array-key, mixed> $bindings
     *
     * @return list<T>
     *
     * @throws EntityMappingException When the class is not a valid entity or a row cannot be hydrated
     * @throws MysqlQueryException    When the statement fails
     * @throws Throwable              When acquiring the database fails
     */
    public function query(string $class, string $sql, array $bindings = []): array
    {
        $metadata = $this->metadata->get($class);
        $rows = $this->backend->select($metadata->connection, $sql, $bindings);

        /* @var list<T> */
        return $this->loader->load($metadata, $rows, $this->backend->timeZone($metadata->connection));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return EntityQuery<T> A query of every entity of the class, which names properties
     *
     * @throws EntityMappingException When the class is not a valid entity
     * @throws Throwable              When acquiring the database fails
     */
    public function from(string $class): EntityQuery
    {
        $metadata = $this->metadata->get($class);

        /* @var EntityQuery<T> */
        return new EntityQuery(
            $metadata,
            $this->backend->table($metadata->connection, $metadata->table),
            $this->loader,
            $this->relations,
            $this->backend->timeZone($metadata->connection),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return Repository<T> The repository of the class
     *
     * @throws EntityMappingException When the class is not a valid entity
     */
    public function repository(string $class): Repository
    {
        $this->metadata->get($class);

        return new Repository($this, $class);
    }

    /**
     * Load relations of entities that were already read, as an entity query's with() does for the entities that it
     * reads, given as relation paths or as arrays that key a constraint by its path: 'posts' sets each entity's posts,
     * 'posts.comments' their comments too, and ['posts' => fn (EntityQuery $query) => $query->where('published', true)
     * ->orderBy('id')] loads the posts that the constraint's conditions match, in its order. Each relation of each path
     * runs one statement for each 1000 distinct keys, and sets the relation again on every entity, including one whose
     * relation was loaded.
     *
     * @param list<object>|object $entities     Entities of one class
     * @param array|string        ...$relations Paths, or arrays of paths and of constraint Closures keyed by their path
     *
     * @throws EntityMappingException         When the class is not a valid entity, a path names a property that
     *                                        declares no relation, a relation's mapping is invalid, an entity's key
     *                                        property is not initialized, or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the entities are not of one class, a relation is neither a path nor
     *                                        a constraint keyed by one, a constraint returns no query of the related
     *                                        class, or a column type refuses a key
     * @throws InvalidEntityQueryException    When a constraint limits or offsets its query
     * @throws Throwable                      When a constraint throws, or acquiring the database or running a
     *                                        statement fails, which passes unchanged
     */
    public function load(array|object $entities, string|array ...$relations): void
    {
        $entities = is_array($entities) ? array_values($entities) : [
            $entities,
        ];

        if ([] === $entities) {
            return;
        }

        $class = $entities[0]::class;

        foreach ($entities as $entity) {
            if ($class !== $entity::class) {
                throw new InvalidEntityArgumentException(sprintf(
                    'load() takes entities of one class; %s and %s were given.',
                    $class,
                    $entity::class,
                ));
            }
        }

        $metadata = $this->metadata->get($class);
        $this->relations->load($metadata, $entities, $this->relations->tree($metadata, [], array_values($relations)));
    }

    /**
     * The entity is an instance of the class that declares the relation, so reading its property cannot fail.
     *
     * @return bool Whether a load set the relation, which is otherwise an uninitialized property
     *
     * @throws EntityMappingException When the class is not a valid entity, the property declares no relation, or the
     *                                relation's mapping is invalid
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    public function isLoaded(object $entity, string $relation): bool
    {
        $metadata = $this->metadata->get($entity::class);

        return $this->metadata->relation($metadata, $relation)->property->isInitialized($entity);
    }

    /**
     * Insert the entity's row, after setting its CreatedAt and UpdatedAt columns when they hold no date. When its
     * generated id is null or not initialized, MySQL generates it with AUTO_INCREMENT and the entity receives it. A
     * loaded BelongsTo that the inserted foreign key does not name becomes uninitialized.
     *
     * EntityInserting is dispatched before the insert checks the entity or sets its timestamps, and EntityInserted
     * once the row is committed.
     *
     * @throws OperationVetoedException When a listener vetoed the insert, before any statement
     * @throws EntityMappingException   When the class is not a valid entity, a property is not initialized, a readonly
     *                                  generated id is already set, or MySQL generated no AUTO_INCREMENT value for a
     *                                  generated id, after the row is inserted
     * @throws Throwable                When a listener, acquiring the database, or running the statement fails; a
     *                                  listener of EntityInserted outside a transaction fails as super-kernel/mysql's
     *                                  TransactionCallbackException, after the row was written
     */
    public function insert(object $entity): void
    {
        $this->writer->insert($this->metadata->get($entity::class), $entity);
    }

    /**
     * Update the columns of the entity's row, found by its id, that changed since the entity was read or written, and
     * every column of an entity that was neither, such as one created with new or unserialized. When another column
     * changes, the UpdatedAt column is set unless it changed too. When nothing changed, no statement runs.
     *
     * The entity becomes the coroutine's entity of its row once it holds every column as read or written; one that
     * query() read without all its columns stays apart until its writes cover every column that it did not read.
     *
     * A loaded BelongsTo writes no column: when the update changes its foreign key and the relation no longer matches,
     * the relation becomes uninitialized; when the key stays unchanged, such a relation is refused before any
     * statement.
     *
     * Once the update found columns to write, EntityUpdating is dispatched with their properties, and what its
     * listeners changed is written too; EntityUpdated follows once the row is committed. An update that writes
     * nothing dispatches neither.
     *
     * @throws OperationVetoedException       When a listener vetoed the update, before any statement
     * @throws EntityMappingException         When the class is not a valid entity, the entity has no id, or a property
     *                                        that must be written is not initialized
     * @throws InvalidEntityArgumentException When a loaded BelongsTo holds what its unchanged foreign key does not name
     * @throws Throwable                      When a listener, acquiring the database, or running the statement fails; a
     *                                        listener of EntityUpdated outside a transaction fails as
     *                                        super-kernel/mysql's TransactionCallbackException, after the row was
     *                                        written
     */
    public function update(object $entity): void
    {
        $this->writer->update($this->metadata->get($entity::class), $entity);
    }

    /**
     * Update the entity when it was read or written and has an id; otherwise insert it when its generated id is null or
     * not initialized, and update every column when that id holds a value.
     *
     * The entity becomes the coroutine's entity of its row, and a loaded BelongsTo is kept true to its foreign key, as
     * update() says. It dispatches the events of the insert or update that it runs.
     *
     * @throws OperationVetoedException       When a listener vetoed the insert or update, before any statement
     * @throws EntityMappingException         When the class is not a valid entity, it was neither read nor written and
     *                                        its id is not generated, or a property is not initialized
     * @throws InvalidEntityArgumentException When a loaded BelongsTo holds what its unchanged foreign key does not name
     * @throws Throwable                      When a listener, acquiring the database, or running the statement
     *                                        fails, as insert() and update() say
     */
    public function save(object $entity): void
    {
        $metadata = $this->metadata->get($entity::class);
        $id = EntityValues::identifier($metadata, $entity);

        if (null !== $id && null !== $this->snapshots->get($entity)) {
            $this->writer->update($metadata, $entity);

            return;
        }

        if (!$metadata->generated) {
            throw new EntityMappingException(sprintf(
                '%s has an id that MySQL does not generate; use insert() or update() for it.',
                $entity::class,
            ));
        }

        if (null === $id) {
            $this->writer->insert($metadata, $entity);
        } else {
            $this->writer->update($metadata, $entity);
        }
    }

    /**
     * Delete the entity's row, found by its id, and forget the entity. EntityDeleting is dispatched before the
     * statement, and EntityDeleted once the delete is committed.
     *
     * @throws OperationVetoedException When a listener vetoed the delete, before any statement
     * @throws EntityMappingException   When the class is not a valid entity or the entity has no id
     * @throws Throwable                When a listener, acquiring the database, or running the statement fails; a
     *                                  listener of EntityDeleted outside a transaction fails as super-kernel/mysql's
     *                                  TransactionCallbackException, after the row was deleted
     */
    public function delete(object $entity): void
    {
        $this->writer->delete($this->metadata->get($entity::class), $entity);
    }

    /**
     * Read the entity's row again and overwrite every column property, apart from a readonly one that holds a value,
     * discarding its changes; it becomes the coroutine's entity of the row. A loaded BelongsTo that the foreign key it
     * read no longer names becomes uninitialized.
     *
     * @throws EntityNotFoundException        When its row no longer exists
     * @throws EntityMappingException         When the class is not a valid entity, the entity has no id, or the row
     *                                        cannot be hydrated
     * @throws InvalidEntityArgumentException When a column type refuses a foreign key
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function refresh(object $entity): void
    {
        $metadata = $this->metadata->get($entity::class);
        $id = EntityValues::identifier($metadata, $entity) ?? throw new EntityMappingException(sprintf(
            'The %s to refresh has no id.',
            $entity::class,
        ));
        $connection = $metadata->connection;
        $timeZone = $this->backend->timeZone($connection);
        $criterion = ColumnValues::toCriterion($metadata->id, $id, $timeZone);
        $row = $this->backend
            ->table($connection, $metadata->table)
            ->select(...$metadata->columnNames())
            ->where($metadata->id->column, $criterion)
            ->first() ?? throw new EntityNotFoundException(sprintf(
                'The %s to refresh no longer has its row.',
                $entity::class,
            ));
        EntityValues::fill($metadata, $entity, $row, $timeZone);
        $this->snapshots->take($metadata, $entity, $timeZone);
        $this->loaded->unload($entity, $this->loaded->stale($metadata, $entity));
        $map = $this->maps->of($connection);
        $key = IdentityKey::of($criterion);

        if (null === $key) {
            $map->track($entity);
        } else {
            $map->put($metadata->class->getName(), $key, $entity);
        }

        $this->backend->afterRollBack($connection, $map->onRollBack);
    }

    /**
     * Tell whether the entity holds values that its row does not: a column that changed since the entity was read or
     * written, as update() and save() would write it, every column that it read after a rollback undid its reads or
     * writes, and any entity that was neither read nor written, such as one created with new or whose row it deleted.
     * No statement runs.
     *
     * @return bool Whether the entity differs from its row as it was last read or written
     *
     * @throws EntityMappingException When the class is not a valid entity, a property that was read is no longer
     *                                initialized, or a value cannot be written
     * @throws Throwable              When acquiring the database fails
     */
    public function isDirty(object $entity): bool
    {
        $metadata = $this->metadata->get($entity::class);
        $snapshot = $this->snapshots->get($entity);

        return null === $snapshot
            || [] !== Changes::of($metadata, $entity, $snapshot, $this->backend->timeZone($metadata->connection));
    }

    /**
     * Forget the entity as the coroutine's entity of its row, so that the next read creates another object.
     *
     * @throws EntityMappingException When the class is not a valid entity
     */
    public function detach(object $entity): void
    {
        $this->maps->of($this->metadata->get($entity::class)->connection)->remove($entity);
    }

    /**
     * Forget the coroutine's entities, so that later reads create new objects, as a long-running coroutine does to
     * release them.
     *
     * @param string|null $connection The configuration item as the entities' Table names it; null forgets every item
     */
    public function clear(?string $connection = null): void
    {
        $this->maps->clear($connection);
    }
}
