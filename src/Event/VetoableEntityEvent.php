<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Event;

use Psr\EventDispatcher\StoppableEventInterface;

/**
 * An event that the entity manager dispatches before it writes a row: a listener may still change the entity, whose
 * statement then writes it as the listeners left it, or veto the operation, which stops the event and makes the
 * operation raise OperationVetoedException before any statement.
 */
abstract class VetoableEntityEvent extends EntityEvent implements StoppableEventInterface
{
    private ?string $vetoReason = null;

    /**
     * Refuse the operation: the event stops, so no later listener receives it, and the operation raises
     * OperationVetoedException with the reason. A later veto keeps the first reason.
     */
    public function veto(string $reason): void
    {
        $this->vetoReason ??= $reason;
    }

    /** @return string|null The reason of the veto, or null while no listener vetoed the operation */
    public function vetoReason(): ?string
    {
        return $this->vetoReason;
    }

    public function isPropagationStopped(): bool
    {
        return null !== $this->vetoReason;
    }
}
