<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/**
 * An event of the entity manager about one entity's row: a listener of this class receives the six events of inserts,
 * updates, and deletes, as a PSR-14 dispatcher matches a listener of a class to its subclasses.
 */
abstract class EntityEvent
{
    /** @param object $entity The entity whose row is written, the same object that the operation was given */
    public function __construct(public readonly object $entity)
    {
    }
}
