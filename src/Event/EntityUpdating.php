<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/**
 * Dispatched before an entity's row is updated, once the update found properties to write and before it sets UpdatedAt,
 * so that a listener may change more properties, which the update then writes too, or veto the update. An update that
 * finds nothing to write runs no statement and dispatches no event.
 */
final class EntityUpdating extends VetoableEntityEvent
{
    /**
     * @param object       $entity            The entity whose row is updated
     * @param list<string> $changedProperties The properties whose columns the update found to write before its
     *                                        listeners ran, in the order the entity declares them; neither the id nor
     *                                        an UpdatedAt that the update sets itself is among them
     */
    public function __construct(object $entity, public readonly array $changedProperties)
    {
        parent::__construct($entity);
    }
}
