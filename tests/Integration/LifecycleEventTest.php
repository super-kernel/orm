<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use RuntimeException;
use SuperKernel\Mysql\Exception\TransactionCallbackException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Event\EntityDeleted;
use SuperKernel\Orm\Event\EntityDeleting;
use SuperKernel\Orm\Event\EntityEvent;
use SuperKernel\Orm\Event\EntityInserted;
use SuperKernel\Orm\Event\EntityInserting;
use SuperKernel\Orm\Event\EntityUpdated;
use SuperKernel\Orm\Event\EntityUpdating;
use SuperKernel\Orm\Event\VetoableEntityEvent;
use SuperKernel\Orm\Exception\OperationVetoedException;
use SuperKernel\Orm\Tests\Fixture\Entity\Account;
use SuperKernel\Orm\Tests\Fixture\Entity\Author;
use SuperKernel\Orm\Tests\Fixture\Event\RecordingDispatcher;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use Throwable;

use function array_map;

/**
 * Covers the entity events against MySQL: each vetoable event before its statement, each committed event after the
 * outermost commit or at once outside a transaction, none after a rollback, and the switch of withoutEvents().
 */
final class LifecycleEventTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testWritesDispatchTheirEventsAroundTheirStatementsOutsideATransaction(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql) use ($events): void {
            $rows = [];
            $events->listeners[] = static function (object $event) use ($mysql, &$rows): void {
                $rows[] = (int) $mysql->get()->selectOne('SELECT COUNT(*) AS n FROM authors')['n'];
            };
            $ada = self::author('Ada');
            $entities->insert($ada);

            self::assertSame([
                EntityInserting::class,
                EntityInserted::class,
            ], self::classes($events));
            self::assertSame([
                0,
                1,
            ], $rows);
            self::assertInstanceOf(EntityInserted::class, $events->events[1]);
            self::assertSame($ada, $events->events[1]->entity);
            self::assertSame(1, $ada->id);

            $events->events = [];
            $entities->update($ada);
            $entities->save($ada);

            self::assertSame([], $events->events);

            $ada->name = 'Ada Lovelace';
            $entities->save($ada);

            self::assertSame([
                EntityUpdating::class,
                EntityUpdated::class,
            ], self::classes($events));
            self::assertInstanceOf(EntityUpdating::class, $events->events[0]);
            self::assertSame([
                'name',
            ], $events->events[0]->changedProperties);
            self::assertInstanceOf(EntityUpdated::class, $events->events[1]);
            self::assertSame([
                'name',
            ], $events->events[1]->changedProperties);

            $events->events = [];
            $rows = [];
            $entities->delete($ada);

            self::assertSame([
                EntityDeleting::class,
                EntityDeleted::class,
            ], self::classes($events));
            self::assertSame([
                1,
                0,
            ], $rows);
        }, events: $events);
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAVetoRaisesBeforeTheStatementAndLeavesTheRow(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql) use ($events): void {
            $veto = true;
            $events->listeners[] = static function (object $event) use (&$veto): void {
                if ($veto && $event instanceof VetoableEntityEvent) {
                    $event->veto('Authors are read-only.');
                }
            };
            $ada = self::author('Ada');

            try {
                $entities->insert($ada);
                self::fail('A vetoed insert must raise.');
            } catch (OperationVetoedException $exception) {
                self::assertSame(
                    'The insert of ' . Author::class . ' was vetoed: Authors are read-only.',
                    $exception->getMessage(),
                );
                self::assertSame($ada, $exception->event->entity);
            }

            self::assertNull($ada->id);
            self::assertSame(0, $entities->count(Author::class));

            $veto = false;
            $entities->insert($ada);
            $veto = true;
            $ada->name = 'Ada Lovelace';
            $updates = self::updates($mysql);

            try {
                $entities->update($ada);
                self::fail('A vetoed update must raise.');
            } catch (OperationVetoedException $exception) {
                self::assertSame(
                    'The update of ' . Author::class . ' was vetoed: Authors are read-only.',
                    $exception->getMessage(),
                );
                self::assertInstanceOf(EntityUpdating::class, $exception->event);
            }

            self::assertSame($updates, self::updates($mysql));
            self::assertTrue($entities->isDirty($ada));
            self::assertSame('Ada', $mysql->get()->selectOne('SELECT name FROM authors')['name'] ?? null);

            try {
                $entities->delete($ada);
                self::fail('A vetoed delete must raise.');
            } catch (OperationVetoedException $exception) {
                self::assertInstanceOf(EntityDeleting::class, $exception->event);
            }

            self::assertSame(1, $entities->count(Author::class));
            self::assertSame([
                EntityInserting::class,
                EntityInserting::class,
                EntityInserted::class,
                EntityUpdating::class,
                EntityDeleting::class,
            ], self::classes($events));
        }, events: $events);
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTheStatementWritesTheEntityAsTheVetoableEventsListenersLeftIt(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql) use ($events): void {
            $events->listeners[] = static function (object $event): void {
                if ($event instanceof EntityInserting && $event->entity instanceof Account) {
                    self::assertNull($event->entity->createdAt);
                    $event->entity->owner = 'Filled in';
                }

                if ($event instanceof EntityUpdating && $event->entity instanceof Author) {
                    if ('REVERTED' === $event->entity->name) {
                        $event->entity->name = 'Ada Lovelace';
                    } else {
                        $event->entity->code = 'AL';
                    }
                }
            };
            $account = new Account();
            $entities->insert($account);

            self::assertSame('Filled in', $mysql->get()->selectOne('SELECT owner FROM accounts')['owner'] ?? null);
            self::assertNotNull($account->createdAt);

            $account->owner = 'Changed';
            $events->events = [];
            $entities->update($account);

            self::assertInstanceOf(EntityUpdating::class, $events->events[0]);
            self::assertSame([
                'owner',
            ], $events->events[0]->changedProperties);
            self::assertInstanceOf(EntityUpdated::class, $events->events[1]);
            self::assertSame([
                'owner',
                'updatedAt',
            ], $events->events[1]->changedProperties);

            $ada = self::author('Ada');
            $entities->insert($ada);
            $ada->name = 'Ada Lovelace';
            $events->events = [];
            $entities->update($ada);

            self::assertSame([
                'name' => 'Ada Lovelace',
                'code' => 'AL',
            ], $mysql->get()->selectOne('SELECT name, code FROM authors'));
            self::assertInstanceOf(EntityUpdated::class, $events->events[1]);
            self::assertSame([
                'name',
                'code',
            ], $events->events[1]->changedProperties);

            $ada->name = 'REVERTED';
            $events->events = [];
            $updates = self::updates($mysql);
            $entities->update($ada);

            self::assertSame($updates, self::updates($mysql));
            self::assertSame([
                EntityUpdating::class,
            ], self::classes($events));
            self::assertFalse($entities->isDirty($ada));
        }, events: $events);
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testCommittedEventsWaitForTheOutermostCommit(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql) use ($events): void {
            $ada = self::author('Ada');
            $entities->transaction(Author::class, static function () use ($entities, $events, $ada): void {
                $entities->insert($ada);
                $entities->transaction(Author::class, static function () use ($entities, $ada): void {
                    $ada->name = 'Ada Lovelace';
                    $entities->update($ada);
                });

                self::assertSame([
                    EntityInserting::class,
                    EntityUpdating::class,
                ], self::classes($events));
            });

            self::assertSame([
                EntityInserting::class,
                EntityUpdating::class,
                EntityInserted::class,
                EntityUpdated::class,
            ], self::classes($events));
            self::assertSame(0, $mysql->get()->transactionLevel());
        }, events: $events);
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testARollbackAlsoToASavepointDispatchesNoCommittedEvent(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities) use ($events): void {
            $cause = new RuntimeException('roll back');

            try {
                $entities->transaction(Author::class, static function () use ($entities, $cause): never {
                    $entities->insert(self::author('Ada'));

                    throw $cause;
                });
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertSame([
                EntityInserting::class,
            ], self::classes($events));

            $events->events = [];
            $grace = self::author('Grace');
            $entities->transaction(Author::class, static function () use ($entities, $grace, $cause): void {
                $entities->insert($grace);

                try {
                    $entities->transaction(Author::class, static function () use ($entities, $cause): never {
                        $entities->insert(self::author('Alan'));

                        throw $cause;
                    });
                } catch (RuntimeException $exception) {
                    self::assertSame($cause, $exception);
                }
            });

            self::assertSame([
                EntityInserting::class,
                EntityInserting::class,
                EntityInserted::class,
            ], self::classes($events));
            self::assertInstanceOf(EntityInserted::class, $events->events[2]);
            self::assertSame($grace, $events->events[2]->entity);
            self::assertSame(1, $entities->count(Author::class));
        }, events: $events);
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testWithoutEventsDecidesWhenAWriteRunsNotWhenItCommits(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql) use ($events): void {
            $ada = self::author('Ada');
            $entities->transaction(Author::class, static function () use ($entities, $ada): void {
                $entities->insert($ada);
                $entities->withoutEvents(static function () use ($entities): void {
                    $entities->insert(self::author('Grace'));
                });
            });

            self::assertSame([
                EntityInserting::class,
                EntityInserted::class,
            ], self::classes($events));
            self::assertInstanceOf(EntityInserted::class, $events->events[1]);
            self::assertSame($ada, $events->events[1]->entity);

            $events->events = [];
            $database = $mysql->get();
            $database->beginTransaction();
            $entities->insert(self::author('Alan'));
            $entities->withoutEvents(static function () use ($database): void {
                $database->commit();
            });

            self::assertSame([
                EntityInserting::class,
                EntityInserted::class,
            ], self::classes($events));
            self::assertSame(3, $entities->count(Author::class));
        }, events: $events);
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAFailingListenerOfACommittedEventReportsThatTheWriteCommitted(): void
    {
        $events = new RecordingDispatcher();

        $this->withEntities(static function (EntityManager $entities) use ($events): void {
            $cause = new RuntimeException('The listener failed.');
            $events->listeners[] = static function (object $event) use ($cause): void {
                if ($event instanceof EntityInserted) {
                    throw $cause;
                }
            };

            foreach ([
                'outside a transaction' => static function (Author $author) use ($entities): void {
                    $entities->insert($author);
                },
                'at the commit' => static function (Author $author) use ($entities): void {
                    $entities->transaction(Author::class, static function () use ($entities, $author): void {
                        $entities->insert($author);
                    });
                },
            ] as $case => $write) {
                $author = self::author($case);

                try {
                    $write($author);
                    self::fail('The failure of the listener must reach the caller ' . $case . '.');
                } catch (TransactionCallbackException $exception) {
                    self::assertTrue($exception->committed, $case);
                    self::assertSame([
                        $cause,
                    ], $exception->failures, $case);
                }

                self::assertNotNull($author->id, $case);
                self::assertSame($author, $entities->find(Author::class, $author->id), $case);
            }

            self::assertSame(2, $entities->count(Author::class));
        }, events: $events);
    }

    private static function author(string $name): Author
    {
        $author = new Author();
        $author->name = $name;

        return $author;
    }

    /** @return list<class-string<EntityEvent>> The classes of the recorded events, in order */
    private static function classes(RecordingDispatcher $events): array
    {
        /* @var list<class-string<EntityEvent>> */
        return array_map(static fn(object $event): string => $event::class, $events->events);
    }
}
