<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Event;

use Closure;
use Psr\EventDispatcher\EventDispatcherInterface;
use SuperKernel\Attribute\Provider;

#[Provider(EventDispatcherInterface::class)]
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> Every event dispatched, in order */
    public array $events = [];

    /** @var list<Closure(object): void> Called with each event once it is recorded */
    public array $listeners = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        foreach ($this->listeners as $listener) {
            $listener($event);
        }

        return $event;
    }
}
