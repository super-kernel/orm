<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use Throwable;

/**
 * Reads the entities of one class through the entity manager. A repository of the application's own takes the
 * EntityManager by injection and keeps the one of its class from EntityManager::repository().
 *
 * @template T of object
 */
final readonly class Repository
{
    /**
     * @internal the entity manager creates the repository of a class
     *
     * @param class-string<T> $class
     */
    public function __construct(private EntityManager $entities, private string $class)
    {
    }

    /**
     * @return T|null The entity whose id is the given one, or null when there is none
     *
     * @throws EntityMappingException         When a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the id does not suit the id column
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function find(int|string $id): ?object
    {
        return $this->entities->find($this->class, $id);
    }

    /**
     * @return T The entity whose id is the given one
     *
     * @throws EntityNotFoundException        When there is none
     * @throws EntityMappingException         When a row cannot be hydrated
     * @throws InvalidEntityArgumentException When the id does not suit the id column
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function findOrFail(int|string $id): object
    {
        return $this->entities->findOrFail($this->class, $id);
    }

    /**
     * @param array<string, mixed>  $criteria Values keyed by property name, as EntityManager::findBy() takes them
     * @param array<string, string> $orderBy  ASC or DESC keyed by property name
     *
     * @return T|null The first matching entity, or null when none matches
     *
     * @throws EntityMappingException         When a criterion names no column, or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When a criterion does not suit its column, or an order direction is
     *                                        invalid
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function findOneBy(array $criteria, array $orderBy = []): ?object
    {
        return $this->entities->findOneBy($this->class, $criteria, $orderBy);
    }

    /**
     * @param array<string, mixed>  $criteria Values keyed by property name, as EntityManager::findBy() takes them
     * @param array<string, string> $orderBy  ASC or DESC keyed by property name
     *
     * @return list<T> Every matching entity
     *
     * @throws EntityMappingException         When a criterion names no column, or a row cannot be hydrated
     * @throws InvalidEntityArgumentException When a criterion does not suit its column, or an order direction, the
     *                                        limit, or the offset is invalid
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function findBy(array $criteria = [], array $orderBy = [], ?int $limit = null, ?int $offset = null): array
    {
        return $this->entities->findBy($this->class, $criteria, $orderBy, $limit, $offset);
    }

    /**
     * @param array<string, mixed> $criteria Values keyed by property name, as EntityManager::findBy() takes them
     *
     * @return int The number of matching rows
     *
     * @throws EntityMappingException         When a criterion names no column
     * @throws InvalidEntityArgumentException When a criterion does not suit its column
     * @throws Throwable                      When acquiring the database or running the query fails
     */
    public function count(array $criteria = []): int
    {
        return $this->entities->count($this->class, $criteria);
    }

    /**
     * @return EntityQuery<T> A query of every entity of the class
     *
     * @throws Throwable When acquiring the database fails
     */
    public function query(): EntityQuery
    {
        return $this->entities->from($this->class);
    }
}
