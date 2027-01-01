<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/**
 * Dispatched once an entity's deleted row is committed: after the outermost commit of the transaction in which it was
 * deleted, or at once outside a transaction, and never when the delete is rolled back. The entity keeps its values and
 * id.
 */
final class EntityDeleted extends EntityEvent
{
}
