<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/** Dispatched before an entity's row is deleted, so that a listener may veto the delete. */
final class EntityDeleting extends VetoableEntityEvent
{
}
