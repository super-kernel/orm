<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use DateTimeImmutable;
use RuntimeException;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Tests\Fixture\Entity\ArchivedNote;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use Swoole\Coroutine\Channel;
use Throwable;

use function Swoole\Coroutine\go;

/** Covers the identity map of each coroutine and configuration item, and its invalidation by a rollback. */
final class IdentityMapTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testEveryReadOfARowGivesTheSameObjectUntilItIsForgotten(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $entities->insert(self::ada());
            $entities->clear();
            $ada = $entities->find(Member::class, 1);

            self::assertInstanceOf(Member::class, $ada);
            self::assertSame($ada, $entities->find(Member::class, '1'));
            self::assertSame($ada, $entities->findOneBy(Member::class, [
                'name' => 'Ada',
            ]));
            self::assertSame($ada, $entities->query(Member::class, 'SELECT * FROM members')[0]);
            self::assertSame($ada, $entities->from(Member::class)->where('name', 'Ada')->first());
            self::assertSame($ada, $entities->repository(Member::class)->findOrFail(1));

            // A read returns the entity as it is, also after the row changed, until refresh() reads it again.
            $mysql->get()->execute("UPDATE members SET name = 'Ada Lovelace'");
            $ada->points = 1.5;

            self::assertSame('Ada', $entities->find(Member::class, 1)?->name);

            $entities->refresh($ada);

            self::assertSame('Ada Lovelace', $ada->name);
            self::assertNull($ada->points);

            $entities->detach($ada);
            $other = $entities->find(Member::class, 1);

            self::assertInstanceOf(Member::class, $other);
            self::assertNotSame($ada, $other);
            self::assertSame($other, $entities->find(Member::class, 1));

            $entities->delete($ada);

            self::assertNull($entities->find(Member::class, 1));

            try {
                $entities->refresh($other);
                self::fail('Refreshing an entity whose row was deleted must fail.');
            } catch (EntityNotFoundException $exception) {
                self::assertSame(
                    'The ' . Member::class . ' to refresh no longer has its row.',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testClearForgetsTheEntitiesOfOneItemOrOfAll(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::ada();
            $entities->insert($ada);
            $note = new ArchivedNote();
            $note->text = 'kept';
            $entities->insert($note);

            $entities->clear('archive');

            self::assertSame($ada, $entities->find(Member::class, 1));
            self::assertNotSame($note, $entities->find(ArchivedNote::class, 1));

            $entities->clear();

            self::assertNotSame($ada, $entities->find(Member::class, 1));
        });
    }

    /** @throws Throwable When a statement, a coroutine, or the pool fails */
    public function testEachCoroutineHasItsOwnEntities(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::ada();
            $entities->insert($ada);
            $channel = new Channel(2);

            foreach ([
                'first',
                'second',
            ] as $name) {
                go(static function () use ($entities, $channel, $name): void {
                    try {
                        $member = $entities->find(Member::class, 1);
                        $channel->push([
                            $member,
                            $member === $entities->find(Member::class, 1),
                            $member?->name,
                        ]);

                        if (null !== $member) {
                            // An unsaved change stays with this coroutine's object.
                            $member->name = $name;
                        }
                    } catch (Throwable $exception) {
                        $channel->push($exception);
                    }
                });
            }

            $first = $channel->pop(5.0);
            $second = $channel->pop(5.0);

            foreach ([
                $first,
                $second,
            ] as $result) {
                if ($result instanceof Throwable) {
                    throw $result;
                }

                self::assertIsArray($result);
                self::assertTrue($result[1]);
                self::assertSame('Ada', $result[2]);
                self::assertNotSame($ada, $result[0]);
            }

            self::assertIsArray($first);
            self::assertIsArray($second);
            self::assertNotSame($first[0], $second[0]);
            self::assertSame($ada, $entities->find(Member::class, 1));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testARollbackForgetsTheEntitiesAndWritesTheirChangesAgain(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $entities->insert(self::ada());
            $entities->clear();
            $ada = $entities->find(Member::class, 1);
            self::assertInstanceOf(Member::class, $ada);

            try {
                $mysql->get()->transaction(static function () use ($entities, $ada): void {
                    $ada->name = 'Ada Lovelace';
                    $entities->save($ada);

                    throw new RuntimeException('undo');
                });
            } catch (RuntimeException) {
            }

            $read = $entities->find(Member::class, 1);

            self::assertNotSame($ada, $read);
            self::assertSame('Ada', $read?->name);
            self::assertSame('Ada Lovelace', $ada->name);

            // The snapshot no longer matches the row, so the next save writes the change again.
            $updates = self::updates($mysql);
            $entities->save($ada);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertSame('Ada Lovelace', $mysql->get()->scalar('SELECT name FROM members WHERE id = 1'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testARollbackToASavepointForgetsWhatItRead(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $entities->insert(self::ada());
            $entities->clear();
            $database = $mysql->get();

            $database->transaction(static function (Database $database) use ($entities): void {
                $outer = $entities->find(Member::class, 1);

                try {
                    $database->transaction(static function () use ($entities): void {
                        $inner = $entities->find(Member::class, 1);
                        self::assertInstanceOf(Member::class, $inner);
                        $inner->name = 'Grace';
                        $entities->save($inner);

                        throw new RuntimeException('undo the savepoint');
                    });
                } catch (RuntimeException) {
                }

                $read = $entities->find(Member::class, 1);

                self::assertNotSame($outer, $read);
                self::assertSame('Ada', $read?->name);
            });

            self::assertSame('Ada', $database->scalar('SELECT name FROM members WHERE id = 1'));
        });
    }

    private static function ada(): Member
    {
        $member = new Member();
        $member->name = 'Ada';
        $member->joinedAt = new DateTimeImmutable('2026-12-01 10:00:00');

        return $member;
    }
}
