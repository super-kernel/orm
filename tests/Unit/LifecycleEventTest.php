<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Unit;

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use ReflectionException;
use RuntimeException;
use SuperKernel;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Orm\Backend\MysqlBackend;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Event\EntityDeleted;
use SuperKernel\Orm\Event\EntityDeleting;
use SuperKernel\Orm\Event\EntityEvent;
use SuperKernel\Orm\Event\EntityInserted;
use SuperKernel\Orm\Event\EntityInserting;
use SuperKernel\Orm\Event\EntityUpdated;
use SuperKernel\Orm\Event\EntityUpdating;
use SuperKernel\Orm\Event\VetoableEntityEvent;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\OperationVetoedException;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Orm\Tests\Fixture\Entity\Author;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Fixture\Event\RecordingDispatcher;
use SuperKernel\Orm\Tests\Support\CoroutineTestCase;
use SuperKernel\Reflector\Reflector;
use SuperKernel\Testing\TestContainer;
use Swoole\Coroutine\Channel;
use Throwable;

use function Swoole\Coroutine\go;

/**
 * Covers the entity events without a database: the veto, the activation by the container's dispatcher, and the
 * switch of withoutEvents(). A Member without its name makes an insert fail after its event, before it borrows a
 * database, so that a vetoing listener tells whether the event was dispatched.
 */
final class LifecycleEventTest extends CoroutineTestCase
{
    public function testAVetoStopsTheEventAndKeepsTheFirstReason(): void
    {
        $member = new Member();
        $event = new EntityUpdating($member, [
            'name',
        ]);

        self::assertInstanceOf(StoppableEventInterface::class, $event);
        self::assertInstanceOf(EntityEvent::class, $event);
        self::assertSame($member, $event->entity);
        self::assertSame([
            'name',
        ], $event->changedProperties);
        self::assertFalse($event->isPropagationStopped());
        self::assertNull($event->vetoReason());

        $event->veto('Rows are read-only.');
        $event->veto('Another reason.');

        self::assertTrue($event->isPropagationStopped());
        self::assertSame('Rows are read-only.', $event->vetoReason());

        foreach ([
            new EntityInserting($member),
            new EntityDeleting($member),
        ] as $vetoable) {
            self::assertInstanceOf(VetoableEntityEvent::class, $vetoable);
        }

        foreach ([
            new EntityInserted($member),
            new EntityUpdated($member, []),
            new EntityDeleted($member),
        ] as $committed) {
            self::assertInstanceOf(EntityEvent::class, $committed);
            self::assertNotInstanceOf(StoppableEventInterface::class, $committed);
        }
    }

    /** @throws Throwable When the container graph fails */
    public function testTheContainerGivesTheEntityManagerItsEventDispatcher(): void
    {
        $container = $this->container(true);
        $events = $container->get(EventDispatcherInterface::class);
        self::assertInstanceOf(RecordingDispatcher::class, $events);
        $events->listeners[] = static function (object $event): void {
            if ($event instanceof VetoableEntityEvent) {
                $event->veto('Rows are read-only.');
            }
        };
        $member = new Member();

        try {
            $container->get(EntityManager::class)->insert($member);
            self::fail('A vetoed insert must raise.');
        } catch (OperationVetoedException $exception) {
            self::assertInstanceOf(OrmExceptionInterface::class, $exception);
            self::assertInstanceOf(RuntimeException::class, $exception);
            self::assertSame(
                'The insert of ' . Member::class . ' was vetoed: Rows are read-only.',
                $exception->getMessage(),
            );
            self::assertInstanceOf(EntityInserting::class, $exception->event);
            self::assertSame($member, $exception->event->entity);
        }

        $author = new Author();
        $author->id = 7;

        try {
            $container->get(EntityManager::class)->delete($author);
            self::fail('A vetoed delete must raise.');
        } catch (OperationVetoedException $exception) {
            self::assertSame(
                'The delete of ' . Author::class . ' was vetoed: Rows are read-only.',
                $exception->getMessage(),
            );
            self::assertInstanceOf(EntityDeleting::class, $exception->event);
        }

        self::assertCount(2, $events->events);
    }

    /** @throws Throwable When the container graph fails */
    public function testWithoutADispatcherTheEntityManagerDispatchesNothing(): void
    {
        $container = $this->container(false);

        self::assertFalse($container->has(EventDispatcherInterface::class));

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(Member::class . '::$name must be initialized before its row is written.');

        $container->get(EntityManager::class)->insert(new Member());
    }

    /** @throws Throwable When the coroutine fails */
    public function testWithoutEventsSwitchesEventsOffForItsCallbackInItsCoroutine(): void
    {
        $events = new RecordingDispatcher();
        $events->listeners[] = static function (object $event): void {
            if ($event instanceof VetoableEntityEvent) {
                $event->veto('Vetoed.');
            }
        };
        $container = TestContainer::create([], [
            MysqlFactory::class => self::mysql(),
        ]);
        $entities = new EntityManager(
            new MysqlBackend(self::mysql()),
            new Reflector(),
            $container,
            $events,
        );

        $this->runCoroutine(static function () use ($entities, $events): void {
            self::assertSame('result', $entities->withoutEvents(static function () use ($entities, $events): string {
                self::assertSame(EntityMappingException::class, self::insert($entities));

                $entities->withoutEvents(static fn(): string => self::insert($entities));

                self::assertSame(EntityMappingException::class, self::insert($entities));

                $channel = new Channel(1);
                go(static function () use ($channel, $entities): void {
                    $channel->push(self::insert($entities));
                });

                self::assertSame(OperationVetoedException::class, $channel->pop(5.0));
                self::assertCount(1, $events->events);

                return 'result';
            }));
            self::assertSame(OperationVetoedException::class, self::insert($entities));

            try {
                $entities->withoutEvents(static function (): never {
                    throw new RuntimeException('The callback failed.');
                });
            } catch (RuntimeException $exception) {
                self::assertSame('The callback failed.', $exception->getMessage());
            }

            self::assertSame(OperationVetoedException::class, self::insert($entities));
            self::assertCount(3, $events->events);
        });
    }

    /**
     * @return class-string<Throwable> The class of what inserting a Member without its name raised
     */
    private static function insert(EntityManager $entities): string
    {
        try {
            $entities->insert(new Member());
        } catch (Throwable $exception) {
            return $exception::class;
        }

        self::fail('The insert must raise.');
    }

    private static function mysql(): MysqlFactory
    {
        return new MysqlFactory(new MysqlPool(), new MysqlOptionLoader(new ConfigurationRegistry([])));
    }

    /**
     * Builds a container that creates the entity manager over items that are absent, so any borrowing fails visibly.
     *
     * @throws ReflectionException When the test container cannot be created
     */
    private function container(bool $withDispatcher): ContainerInterface
    {
        $classes = [
            SuperKernel\Orm\Backend\MysqlBackend::class,
            SuperKernel\Orm\EntityManager::class,
        ];

        if ($withDispatcher) {
            $classes[] = RecordingDispatcher::class;
        }

        return TestContainer::create($classes, [
            MysqlFactory::class => self::mysql(),
        ]);
    }
}
