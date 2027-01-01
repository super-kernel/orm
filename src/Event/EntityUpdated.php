<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/**
 * Dispatched once an entity's updated row is committed: after the outermost commit of the transaction in which it was
 * updated, or at once outside a transaction, and never when the update is rolled back.
 */
final class EntityUpdated extends EntityEvent
{
    /**
     * @param object       $entity            The entity whose row was updated
     * @param list<string> $changedProperties The properties whose columns the update wrote, UpdatedAt included when
     *                                        the update set it, in the order the entity declares them
     */
    public function __construct(object $entity, public readonly array $changedProperties)
    {
        parent::__construct($entity);
    }
}
