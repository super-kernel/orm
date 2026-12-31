<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use SuperKernel\Orm\ActiveRecord\EntityManagerResolver;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use Throwable;

/**
 * Lets an entity class read and write itself: an entity that extends Model gains static methods for its class and
 * instance methods for itself, each of which calls the EntityManager method of the same purpose with the class, so
 * that both ways share one mapping, one identity map per coroutine, one change tracking, one relation loading, and the
 * same exceptions. An entity that extends Model is mapped with Table, Column, and Id as any other.
 *
 * Model keeps no state, static or not: each call takes the EntityManager from the application container that
 * ApplicationContext holds at that moment, so a container set later, as a test sets its own, takes effect at the next
 * call. Before a container exists, ApplicationContext's own exception passes unchanged, and so does the container's
 * when it cannot provide the EntityManager. The methods are final: the EntityManager decides what each one does.
 */
abstract class Model
{
    /**
     * @return EntityQuery<static> A query of every entity of the class, which names properties
     *
     * @throws EntityMappingException When the class is not a valid entity
     * @throws Throwable              When resolving the entity manager or acquiring the database fails
     */
    final public static function query(): EntityQuery
    {
        return EntityManagerResolver::resolve()->from(static::class);
    }

    /**
     * Return the coroutine's entity of the row when one was read or written, without a statement, and read it
     * otherwise.
     *
     * @return static|null The entity whose id is the given one, or null when there is none
     *
     * @throws EntityMappingException         When the class is not a valid entity or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the id does not suit the id column
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the query fails
     */
    final public static function find(int|string $id): ?static
    {
        return EntityManagerResolver::resolve()->find(static::class, $id);
    }

    /**
     * @return static The entity whose id is the given one
     *
     * @throws EntityNotFoundException        When there is none
     * @throws EntityMappingException         When the class is not a valid entity or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the id does not suit the id column
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the query fails
     */
    final public static function findOrFail(int|string $id): static
    {
        return EntityManagerResolver::resolve()->findOrFail(static::class, $id);
    }

    /**
     * @param array<string, mixed>  $criteria Values keyed by property name, as EntityManager::findBy() takes them
     * @param array<string, string> $orderBy  ASC or DESC keyed by property name
     *
     * @return static|null The first matching entity, or null when none matches
     *
     * @throws EntityMappingException         When the class is not a valid entity, a criterion names no column, or a
     *                                        row cannot be hydrated
     * @throws InvalidEntityArgumentException When a criterion does not suit its column, or an order direction is
     *                                        invalid
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the query fails
     */
    final public static function findOneBy(array $criteria, array $orderBy = []): ?static
    {
        return EntityManagerResolver::resolve()->findOneBy(static::class, $criteria, $orderBy);
    }

    /**
     * @param array<string, mixed>  $criteria Values keyed by property name, as EntityManager::findBy() takes them
     * @param array<string, string> $orderBy  ASC or DESC keyed by property name
     *
     * @return list<static> Every matching entity
     *
     * @throws EntityMappingException         When the class is not a valid entity, a criterion names no column, or a
     *                                        row cannot be hydrated
     * @throws InvalidEntityArgumentException When a criterion does not suit its column, or an order direction, the
     *                                        limit, or the offset is invalid
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the query fails
     */
    final public static function findBy(
        array $criteria = [],
        array $orderBy = [],
        ?int  $limit = null,
        ?int  $offset = null,
    ): array
    {
        return EntityManagerResolver::resolve()->findBy(static::class, $criteria, $orderBy, $limit, $offset);
    }

    /**
     * @param array<string, mixed> $criteria Values keyed by property name, as EntityManager::findBy() takes them
     *
     * @return int The number of matching rows
     *
     * @throws EntityMappingException         When the class is not a valid entity or a criterion names no column
     * @throws InvalidEntityArgumentException When a criterion does not suit its column
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the query fails
     */
    final public static function count(array $criteria = []): int
    {
        return EntityManagerResolver::resolve()->count(static::class, $criteria);
    }

    /**
     * Run the callback in a transaction of the class's configuration item, or in a savepoint when one is active:
     * commit when it returns, roll back when it throws, and let its failure pass unchanged, as
     * EntityManager::transaction() does.
     *
     * @template R
     *
     * @param callable(): R $callback
     *
     * @return R The callback's result
     *
     * @throws EntityMappingException When the class is not a valid entity, before any transaction begins
     * @throws Throwable              When resolving the entity manager, acquiring the database, the callback,
     *                                beginning the transaction, or the commit fails, each passing unchanged
     */
    final public static function transaction(callable $callback): mixed
    {
        return EntityManagerResolver::resolve()->transaction(static::class, $callback);
    }

    /**
     * Update the entity when it was read or written and has an id; otherwise insert it when its generated id is null or
     * not initialized, and update every column when that id holds a value, as EntityManager::save() does.
     *
     * @throws EntityMappingException         When the class is not a valid entity, it was neither read nor written and
     *                                        its id is not generated, or a property is not initialized
     * @throws InvalidEntityArgumentException When a loaded BelongsTo holds what its unchanged foreign key does not name
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the statement fails
     */
    final public function save(): void
    {
        EntityManagerResolver::resolve()->save($this);
    }

    /**
     * Insert the entity's row, as EntityManager::insert() does; an entity whose id MySQL does not generate needs it
     * for its first write.
     *
     * @throws EntityMappingException When the class is not a valid entity, a property is not initialized, a readonly
     *                                generated id is already set, or MySQL generated no AUTO_INCREMENT value for a
     *                                generated id, after the row is inserted
     * @throws Throwable              When resolving the entity manager, acquiring the database, or running the
     *                                statement fails
     */
    final public function insert(): void
    {
        EntityManagerResolver::resolve()->insert($this);
    }

    /**
     * Update the columns of the entity's row that changed since it was read or written, and every column of an entity
     * that was neither, as EntityManager::update() does.
     *
     * @throws EntityMappingException         When the class is not a valid entity, the entity has no id, or a property
     *                                        that must be written is not initialized
     * @throws InvalidEntityArgumentException When a loaded BelongsTo holds what its unchanged foreign key does not name
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the statement fails
     */
    final public function update(): void
    {
        EntityManagerResolver::resolve()->update($this);
    }

    /**
     * Delete the entity's row, found by its id, and forget the entity.
     *
     * @throws EntityMappingException When the class is not a valid entity or the entity has no id
     * @throws Throwable              When resolving the entity manager, acquiring the database, or running the
     *                                statement fails
     */
    final public function delete(): void
    {
        EntityManagerResolver::resolve()->delete($this);
    }

    /**
     * Read the entity's row again and overwrite its column properties, discarding its changes, as
     * EntityManager::refresh() does.
     *
     * @throws EntityNotFoundException        When its row no longer exists
     * @throws EntityMappingException         When the class is not a valid entity, the entity has no id, or the row
     *                                        cannot be hydrated
     * @throws InvalidEntityArgumentException When a column type refuses a foreign key
     * @throws Throwable                      When resolving the entity manager, acquiring the database, or running
     *                                        the query fails
     */
    final public function refresh(): void
    {
        EntityManagerResolver::resolve()->refresh($this);
    }

    /**
     * Forget the entity as the coroutine's entity of its row, so that the next read creates another object.
     *
     * @throws EntityMappingException When the class is not a valid entity
     * @throws Throwable              When resolving the entity manager fails
     */
    final public function detach(): void
    {
        EntityManagerResolver::resolve()->detach($this);
    }

    /**
     * Tell whether the entity holds values that its row does not, as EntityManager::isDirty() does.
     *
     * @return bool Whether the entity differs from its row as it was last read or written
     *
     * @throws EntityMappingException When the class is not a valid entity, a property that was read is no longer
     *                                initialized, or a value cannot be written
     * @throws Throwable              When resolving the entity manager or acquiring the database fails
     */
    final public function isDirty(): bool
    {
        return EntityManagerResolver::resolve()->isDirty($this);
    }

    /**
     * Load relations of the entity, given as paths or as arrays that key a constraint by its path, as
     * EntityManager::load() does.
     *
     * @param array|string ...$relations Paths, or arrays of paths and of constraint Closures keyed by their path
     *
     * @throws EntityMappingException         When the class is not a valid entity, a path names a property that
     *                                        declares no relation, a relation's mapping is invalid, a key property is
     *                                        not initialized, or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When a relation is neither a path nor a constraint keyed by one, a
     *                                        constraint returns no query of the related class, or a column type
     *                                        refuses a key
     * @throws InvalidEntityQueryException    When a constraint limits or offsets its query
     * @throws Throwable                      When resolving the entity manager fails, or a constraint throws, or
     *                                        acquiring the database or running a statement fails, which passes
     *                                        unchanged
     */
    final public function load(string|array ...$relations): void
    {
        EntityManagerResolver::resolve()->load($this, ...$relations);
    }

    /**
     * @return bool Whether a load set the relation, which is otherwise an uninitialized property
     *
     * @throws EntityMappingException When the class is not a valid entity, the property declares no relation, or the
     *                                relation's mapping is invalid
     * @throws Throwable              When resolving the entity manager fails
     */
    final public function isLoaded(string $relation): bool
    {
        return EntityManagerResolver::resolve()->isLoaded($this, $relation);
    }
}
