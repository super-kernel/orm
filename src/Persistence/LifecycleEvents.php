<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Persistence;

use Psr\EventDispatcher\EventDispatcherInterface;
use SuperKernel\Context\Context;
use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Event\EntityEvent;
use SuperKernel\Orm\Event\VetoableEntityEvent;
use SuperKernel\Orm\Exception\OperationVetoedException;
use Throwable;
use WeakMap;

use function sprintf;

/**
 * Dispatches the entity events of writes through the PSR-14 dispatcher that the container held when it created the
 * entity manager, unless the coroutine runs them inside withoutEvents(), whose switch lives in its context.
 *
 * @internal
 */
final readonly class LifecycleEvents
{
    public function __construct(private BackendInterface $backend, private ?EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * Dispatch the event before the operation's statement.
     *
     * @param string $operation The operation as the veto's message names it: insert, update, or delete
     *
     * @return bool Whether the event was dispatched, so that listeners may have changed the entity
     *
     * @throws OperationVetoedException When a listener vetoed the operation
     * @throws Throwable                When a listener fails, which passes unchanged
     */
    public function before(VetoableEntityEvent $event, string $operation): bool
    {
        $scopes = Context::get(self::class);

        if (null === $this->dispatcher || ($scopes instanceof WeakMap && $scopes->offsetExists($this))) {
            return false;
        }

        $this->dispatcher->dispatch($event);
        $reason = $event->vetoReason();

        if (null !== $reason) {
            throw new OperationVetoedException($event, sprintf(
                'The %s of %s was vetoed: %s',
                $operation,
                $event->entity::class,
                $reason,
            ));
        }

        return true;
    }

    /**
     * Dispatch the event once the statement that ran is committed: after the outermost commit of the item's active
     * transaction, never when its level is rolled back, and at once outside a transaction.
     *
     * @param string|null $connection The configuration item as the entity's Table names it
     *
     * @throws Throwable When acquiring the database fails, or, outside a transaction, a listener fails, which
     *                   super-kernel/mysql reports as a TransactionCallbackException that says the write committed
     */
    public function after(?string $connection, EntityEvent $event): void
    {
        $scopes = Context::get(self::class);
        $dispatcher = $this->dispatcher;

        if (null === $dispatcher || ($scopes instanceof WeakMap && $scopes->offsetExists($this))) {
            return;
        }

        $this->backend->afterCommit($connection, static function () use ($dispatcher, $event): void {
            $dispatcher->dispatch($event);
        });
    }

    /**
     * Run the callback with the coroutine's events switched off, and switch them on again when it returns or throws,
     * unless an enclosing call switched them off.
     *
     * @template R
     *
     * @param callable(): R $callback
     *
     * @return R The callback's result
     *
     * @throws Throwable When the callback fails, which passes unchanged
     */
    public function withoutEvents(callable $callback): mixed
    {
        $scopes = Context::get(self::class);

        if (!$scopes instanceof WeakMap) {
            /** @var WeakMap<self, true> $scopes */
            $scopes = Context::set(self::class, new WeakMap());
        }

        if ($scopes->offsetExists($this)) {
            return $callback();
        }

        $scopes->offsetSet($this, true);

        try {
            return $callback();
        } finally {
            $scopes->offsetUnset($this);
        }
    }
}
