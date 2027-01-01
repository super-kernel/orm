<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/**
 * Dispatched before an entity's row is inserted, before the insert checks the entity or sets its timestamps, so that a
 * listener may still set properties or veto the insert.
 */
final class EntityInserting extends VetoableEntityEvent
{
}
