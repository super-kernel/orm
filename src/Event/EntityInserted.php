<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

/**
 * Dispatched once an entity's inserted row is committed: after the outermost commit of the transaction in which it was
 * inserted, or at once outside a transaction, and never when the insert is rolled back. The entity holds its generated
 * id.
 */
final class EntityInserted extends EntityEvent
{
}
