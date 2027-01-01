<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use RuntimeException;
use SuperKernel\Orm\Event\VetoableEntityEvent;

/**
 * Reports that a listener vetoed an insert, update, or delete before its statement ran, so that the row is unchanged.
 */
final class OperationVetoedException extends RuntimeException implements OrmExceptionInterface
{
    /** @param VetoableEntityEvent $event The vetoed event, which holds the entity and the reason */
    public function __construct(public readonly VetoableEntityEvent $event, string $message)
    {
        parent::__construct($message);
    }
}
