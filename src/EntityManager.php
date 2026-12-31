<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use Psr\Container\ContainerInterface;
use SuperKernel\Attribute\Provider;
use SuperKernel\Contract\ReflectorInterface;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Identity\IdentityKey;
use SuperKernel\Orm\Identity\IdentityMaps;
use SuperKernel\Orm\Identity\Snapshots;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\Criteria;
use SuperKernel\Orm\Mapping\EntityMetadataRegistry;
use SuperKernel\Orm\Mapping\EntityValues;
use SuperKernel\Orm\Persistence\EntityLoader;
use SuperKernel\Orm\Persistence\EntityWriter;
use Throwable;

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

    /** @internal The container creates the entity manager with its database backend. */
    public function __construct(
        private BackendInterface $backend,
        ReflectorInterface       $reflector,
        ContainerInterface       $container,
    )
    {
        $this->metadata = new EntityMetadataRegistry($reflector, $container);
        $this->snapshots = new Snapshots();
        $this->maps = new IdentityMaps($this->snapshots);
        $this->loader = new EntityLoader($backend, $this->snapshots, $this->maps);
        $this->writer = new EntityWriter($backend, $this->snapshots, $this->maps);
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
     * Insert the entity's row, after setting its CreatedAt and UpdatedAt columns when they hold no date. When its
     * generated id is null or not initialized, MySQL generates it with AUTO_INCREMENT and the entity receives it.
     *
     * @throws EntityMappingException When the class is not a valid entity, a property is not initialized, a readonly
     *                                generated id is already set, or MySQL generated no AUTO_INCREMENT value for a
     *                                generated id, after the row is inserted
     * @throws Throwable              When acquiring the database or running the statement fails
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
     * @throws EntityMappingException When the class is not a valid entity, the entity has no id, or a property that
     *                                must be written is not initialized
     * @throws Throwable              When acquiring the database or running the statement fails
     */
    public function update(object $entity): void
    {
        $this->writer->update($this->metadata->get($entity::class), $entity);
    }

    /**
     * Update the entity when it was read or written and has an id; otherwise insert it when its generated id is null or
     * not initialized, and update every column when that id holds a value.
     *
     * @throws EntityMappingException When the class is not a valid entity, it was neither read nor written and its id
     *                                is not generated, or a property is not initialized
     * @throws Throwable              When acquiring the database or running the statement fails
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
     * Delete the entity's row, found by its id, and forget the entity.
     *
     * @throws EntityMappingException When the class is not a valid entity or the entity has no id
     * @throws Throwable              When acquiring the database or running the statement fails
     */
    public function delete(object $entity): void
    {
        $this->writer->delete($this->metadata->get($entity::class), $entity);
    }

    /**
     * Read the entity's row again and overwrite every column property, apart from a readonly one that holds a value,
     * discarding its changes; it becomes the coroutine's entity of the row.
     *
     * @throws EntityNotFoundException When its row no longer exists
     * @throws EntityMappingException  When the class is not a valid entity, the entity has no id, or the row cannot be
     *                                 hydrated
     * @throws Throwable               When acquiring the database or running the query fails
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
