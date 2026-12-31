<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use Closure;
use WeakMap;

/**
 * Holds the entities of one configuration item that a coroutine read or wrote: one object for each row, and every
 * entity whose snapshot a rollback of the item's transaction undoes.
 *
 * @internal
 */
final class IdentityMap
{
    /** Invalidates the map when the item's transaction is rolled back, as Database::afterRollBack() calls it */
    public readonly Closure $onRollBack;

    /** @var array<string, object> The entity of each row, keyed by its class and id key */
    private array $entities = [];

    /** @var WeakMap<object, string> The key under which each tracked entity was put, or an empty one */
    private WeakMap $tracked;

    public function __construct(private readonly Snapshots $snapshots)
    {
        $this->tracked = new WeakMap();
        $this->onRollBack = $this->invalidate(...);
    }

    /** @param class-string $class */
    public function get(string $class, string $key): ?object
    {
        return $this->entities[$class . "\0" . $key] ?? null;
    }

    /**
     * Make the entity the one of its row, and track it.
     *
     * @param class-string $class
     */
    public function put(string $class, string $key, object $entity): void
    {
        $this->entities[$class . "\0" . $key] = $entity;
        $this->tracked->offsetSet($entity, $class . "\0" . $key);
    }

    /** Track an entity that is not the one of its row, such as one read without all of its columns. */
    public function track(object $entity): void
    {
        $this->tracked->offsetSet($entity, $this->tracked[$entity] ?? '');
    }

    /** Forget the entity as the one of its row; a rollback still marks its snapshot undone. */
    public function remove(object $entity): void
    {
        $key = $this->tracked[$entity] ?? '';

        if ($entity === ($this->entities[$key] ?? null)) {
            unset($this->entities[$key]);
        }
    }

    /**
     * Forget whichever entity is the one of the row, as after its row was deleted.
     *
     * @param class-string $class
     */
    public function forget(string $class, string $key): void
    {
        unset($this->entities[$class . "\0" . $key]);
    }

    public function clear(): void
    {
        $this->entities = [];
    }

    /** Forget every row, and mark the snapshot of every tracked entity undone. */
    public function invalidate(): void
    {
        $this->entities = [];

        foreach ($this->tracked as $entity => $key) {
            $this->snapshots->stale($entity);
        }
    }
}
