<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use SuperKernel\Context\ApplicationContext;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\Backend\MysqlBackend;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\EntityQuery;
use SuperKernel\Orm\Event\EntityDeleted;
use SuperKernel\Orm\Event\EntityDeleting;
use SuperKernel\Orm\Event\EntityInserted;
use SuperKernel\Orm\Event\EntityInserting;
use SuperKernel\Orm\Event\EntityUpdated;
use SuperKernel\Orm\Event\EntityUpdating;
use SuperKernel\Orm\Event\VetoableEntityEvent;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\OperationVetoedException;
use SuperKernel\Orm\Tests\Fixture\ActiveRecord\Novel;
use SuperKernel\Orm\Tests\Fixture\ActiveRecord\Preference;
use SuperKernel\Orm\Tests\Fixture\ActiveRecord\Writer;
use SuperKernel\Orm\Tests\Fixture\Event\RecordingDispatcher;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use SuperKernel\Reflector\Reflector;
use SuperKernel\Testing\TestContainer;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_map;
use function Swoole\Coroutine\go;

/**
 * Covers Model against MySQL: each method calls the entity manager of the application container that is set at the
 * call, sharing its identity map, change tracking, relations, and transactions, in each coroutine apart. Each test runs
 * in its own process, so that the container it sets stays out of every other test.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ModelTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testEachMethodCallsTheEntityManagerAndSharesItsEntities(): void
    {
        $this->withModels(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $ada = new Writer();
            $ada->name = 'Ada';

            self::assertTrue($ada->isDirty());

            $ada->save();

            self::assertSame(1, $ada->id);
            self::assertFalse($ada->isDirty());
            self::assertSame($ada, Writer::find(1));
            self::assertSame($ada, $entities->find(Writer::class, 1));
            self::assertSame($ada, Writer::findOrFail('1'));
            self::assertSame($ada, Writer::findOneBy([
                'name' => 'Ada',
            ]));
            self::assertSame([
                $ada,
            ], Writer::findBy([], [
                'id' => 'desc',
            ], 1, 0));
            self::assertSame(1, Writer::count());
            self::assertSame(0, Writer::count([
                'name' => 'Grace',
            ]));
            self::assertInstanceOf(EntityQuery::class, Writer::query());
            self::assertSame($ada, Writer::query()->where('name', 'Ada')->firstOrFail());
            self::assertNull(Writer::find(2));

            $ada->name = 'Ada Lovelace';

            self::assertTrue($ada->isDirty());
            self::assertTrue($entities->isDirty($ada));

            $before = self::updates($mysql);
            $ada->save();

            self::assertFalse($ada->isDirty());
            self::assertSame($before + 1, self::updates($mysql));

            // A value set back to the one read is no change, so neither save() nor update() runs a statement.
            $ada->name = 'Ada';

            self::assertTrue($ada->isDirty());

            $ada->name = 'Ada Lovelace';

            self::assertFalse($ada->isDirty());

            $ada->update();

            self::assertSame($before + 1, self::updates($mysql));

            $mysql->get()->execute("UPDATE authors SET name = 'Countess'");

            self::assertSame('Ada Lovelace', Writer::find(1)?->name);

            $ada->refresh();

            self::assertSame('Countess', $ada->name);

            $ada->detach();
            $other = Writer::find(1);

            self::assertInstanceOf(Writer::class, $other);
            self::assertNotSame($ada, $other);
            self::assertSame($other, $entities->find(Writer::class, 1));

            $other->delete();

            self::assertSame(0, Writer::count());
            self::assertNull(Writer::find(1));
            self::assertTrue($other->isDirty());

            try {
                Writer::findOrFail(1);
                self::fail('findOrFail() of a missing row must fail.');
            } catch (EntityNotFoundException $exception) {
                self::assertSame('No ' . Writer::class . ' has the id 1.', $exception->getMessage());
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnEntityWhoseIdMysqlDoesNotGenerateIsInsertedAndUpdated(): void
    {
        $this->withModels(static function (EntityManager $entities): void {
            $theme = new Preference();
            $theme->key = 'theme';
            $theme->value = 'dark';

            try {
                $theme->save();
                self::fail('save() cannot tell whether a new entity with an assigned id exists.');
            } catch (EntityMappingException $exception) {
                self::assertSame(
                    Preference::class . ' has an id that MySQL does not generate; use insert() or update() for it.',
                    $exception->getMessage(),
                );
            }

            $theme->insert();

            self::assertSame($theme, Preference::find('theme'));
            self::assertSame($theme, $entities->find(Preference::class, 'theme'));

            $theme->value = 'light';
            $theme->save();
            $entities->clear();

            self::assertSame('light', Preference::findOrFail('theme')->value);

            $copy = new Preference();
            $copy->key = 'theme';
            $copy->value = 'blue';
            $copy->update();
            $entities->clear();

            self::assertSame('blue', Preference::findOrFail('theme')->value);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testATransactionCommitsOrRollsBackOnTheClassesItem(): void
    {
        $this->withModels(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $result = Writer::transaction(static function () use ($mysql): string {
                self::assertSame(1, $mysql->get()->transactionLevel());

                $ada = new Writer();
                $ada->name = 'Ada';
                $ada->save();

                return 'committed';
            });

            self::assertSame('committed', $result);
            self::assertSame(0, $mysql->get()->transactionLevel());
            self::assertSame(1, (int) $mysql->get()->scalar('SELECT COUNT(*) FROM authors'));

            $ada = Writer::findOrFail(1);
            $failure = new RuntimeException('stop');

            try {
                $entities->transaction(Writer::class, static function () use ($ada, $failure): never {
                    $ada->name = 'Ada Lovelace';
                    $ada->save();

                    $grace = new Writer();
                    $grace->name = 'Grace';
                    $grace->save();

                    throw $failure;
                });
            } catch (RuntimeException $exception) {
                self::assertSame($failure, $exception);
            }

            self::assertSame(0, $mysql->get()->transactionLevel());
            self::assertSame(1, Writer::count());
            // The rollback forgot the entities that it undid, so a read creates another object of the row.
            self::assertNotSame($ada, Writer::find(1));
            self::assertSame('Ada', Writer::find(1)?->name);
            self::assertTrue($ada->isDirty());

            try {
                Novel::transaction(static function () use ($mysql): void {
                    $mysql->get()->commit();
                });
                self::fail('A callback that ends a transaction it did not begin must fail.');
            } catch (LogicException $exception) {
                self::assertSame(
                    'A transaction() callback must commit or roll back the transactions it begins, and no other.',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testRelationsLoadThroughWithAndLoad(): void
    {
        $this->withModels(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $database = $mysql->get();
            $database->execute("INSERT INTO authors (name) VALUES ('Ada'), ('Grace')");
            $database->execute(
                "INSERT INTO books (author_id, title) VALUES (1, 'Notes'), (1, 'Sketch'), (2, 'Compiler')",
            );
            $before = self::selects($mysql);
            $writers = Writer::query()->with('novels')->orderBy('id')->get();

            self::assertSame($before + 2, self::selects($mysql));
            self::assertCount(2, $writers);
            self::assertTrue($writers[0]->isLoaded('novels'));
            self::assertSame([
                'Notes',
                'Sketch',
            ], array_map(static fn(Novel $novel): string => $novel->title, $writers[0]->novels));

            $notes = $writers[0]->novels[0];

            self::assertSame($notes, Novel::find(1));
            self::assertFalse($notes->isLoaded('writer'));
            self::assertFalse($entities->isLoaded($notes, 'writer'));

            $notes->load('writer');

            self::assertTrue($notes->isLoaded('writer'));
            self::assertSame($writers[0], $notes->writer);

            $writers[1]->load([
                'novels' => static fn(EntityQuery $query): EntityQuery => $query->where('title', 'Missing'),
            ]);

            self::assertSame([], $writers[1]->novels);

            $entities->load($writers, 'novels.writer');

            self::assertSame($writers[1], $writers[1]->novels[0]->writer);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testASecondContainerTakesEffectAtTheNextCall(): void
    {
        $this->withEntities(static function (
            EntityManager      $entities,
            MysqlFactory       $mysql,
            ContainerInterface $container,
        ): void {
            $mysql->get()->execute("INSERT INTO authors (name) VALUES ('Ada')");
            $other = new EntityManager(new MysqlBackend($mysql), new Reflector(), $container);
            $first = TestContainer::create([], [
                EntityManager::class => $entities,
            ]);
            $second = TestContainer::create([], [
                EntityManager::class => $other,
            ]);

            ApplicationContext::setContainer($first);
            $ada = Writer::find(1);

            self::assertSame($ada, $entities->find(Writer::class, 1));

            ApplicationContext::setContainer($second);
            $copy = Writer::find(1);

            self::assertInstanceOf(Writer::class, $copy);
            self::assertNotSame($ada, $copy);
            self::assertSame($copy, $other->find(Writer::class, 1));

            ApplicationContext::setContainer($first);

            self::assertSame($ada, Writer::find(1));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testEachCoroutineHasItsOwnEntities(): void
    {
        $this->withModels(static function (): void {
            $ada = new Writer();
            $ada->name = 'Ada';
            $ada->save();
            $channel = new Channel(2);

            foreach ([
                'first',
                'second',
            ] as $name) {
                go(static function () use ($channel, $name): void {
                    try {
                        $writer = Writer::findOrFail(1);
                        $channel->push([
                            $writer,
                            $writer === Writer::find(1),
                            $writer->name,
                        ]);
                        // An unsaved change stays with this coroutine's object.
                        $writer->name = $name;
                    } catch (Throwable $exception) {
                        $channel->push($exception);
                    }
                });
            }

            $results = [
                $channel->pop(5.0),
                $channel->pop(5.0),
            ];

            foreach ($results as $result) {
                if ($result instanceof Throwable) {
                    throw $result;
                }

                self::assertIsArray($result);
                self::assertTrue($result[1]);
                self::assertSame('Ada', $result[2]);
                self::assertNotSame($ada, $result[0]);
            }

            self::assertNotSame($results[0][0], $results[1][0]);
            self::assertSame($ada, Writer::find(1));
            self::assertSame('Ada', $ada->name);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testModelCallsDispatchTheEventsOfTheEntityManager(): void
    {
        $events = new RecordingDispatcher();

        $this->withModels(static function (EntityManager $entities, MysqlFactory $mysql) use ($events): void {
            $ada = new Writer();
            $ada->name = 'Ada';
            $ada->save();
            $ada->name = 'Ada Lovelace';
            $ada->update();
            $ada->delete();
            $grace = new Writer();
            $grace->name = 'Grace';
            $entities->insert($grace);

            self::assertSame([
                EntityInserting::class,
                EntityInserted::class,
                EntityUpdating::class,
                EntityUpdated::class,
                EntityDeleting::class,
                EntityDeleted::class,
                EntityInserting::class,
                EntityInserted::class,
            ], array_map(static fn(object $event): string => $event::class, $events->events));

            $events->listeners[] = static function (object $event): void {
                if ($event instanceof VetoableEntityEvent) {
                    $event->veto('Writers are read-only.');
                }
            };
            $grace->name = 'Grace Hopper';

            try {
                $grace->save();
                self::fail('A vetoed save must raise.');
            } catch (OperationVetoedException $exception) {
                self::assertSame(
                    'The update of ' . Writer::class . ' was vetoed: Writers are read-only.',
                    $exception->getMessage(),
                );
            }

            self::assertTrue($grace->isDirty());
            self::assertSame('Grace', $mysql->get()->selectOne('SELECT name FROM authors WHERE id = ?', [
                $grace->id,
            ])['name'] ?? null);
        }, $events);
    }

    /**
     * Run the test in a coroutine against fresh tables, with an application container that serves its entity manager,
     * and with the event dispatcher when one is given.
     *
     * @param Closure(EntityManager, MysqlFactory): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    private function withModels(Closure $test, ?EventDispatcherInterface $events = null): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql) use ($test): void {
            ApplicationContext::setContainer(TestContainer::create([], [
                EntityManager::class => $entities,
            ]));
            $test($entities, $mysql);
        }, events: $events);
    }
}
