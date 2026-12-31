<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\EntityQuery;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Page;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Orm\Tests\Fixture\Entity\Setting;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_map;
use function Swoole\Coroutine\go;

/** Covers entity queries by property name, their checked criteria, pagination, locks, and repositories. */
final class EntityQueryTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testFiltersOrdersAndLimitsByPropertyName(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            self::seed($entities);
            $members = $entities->from(Member::class);

            self::assertSame([
                'Ada',
            ], self::names($members->where('name', 'Ada')));
            self::assertSame([
                'Cid',
                'Dee',
            ], self::names($members->where('points', '>', 2)->orderBy('name')));
            self::assertSame([
                'Ada',
                'Cid',
                'Dee',
            ], self::names($members
                ->where('status', MemberStatus::Active)
                ->where(static fn(EntityQuery $query): EntityQuery => $query
                    ->where('admin', true)
                    ->orWhere('level', MemberLevel::Premium))
                ->orderBy('name')));
            self::assertSame([
                'Bob',
                'Dee',
            ], self::names($members
                ->where('name', 'Bob')
                ->orWhere(static fn(EntityQuery $query): EntityQuery => $query
                    ->where('points', '>=', 4)
                    ->where('admin', true))
                ->orderBy('name')));
            self::assertSame([
                'Bob',
                'Eve',
            ], self::names($members->whereNull('points')->orderBy('name')));
            self::assertSame([
                'Ada',
                'Cid',
                'Dee',
            ], self::names($members->whereNotNull('points')->orderBy('name')));
            self::assertSame([
                'Ada',
                'Bob',
                'Eve',
            ], self::names($members->where('name', 'Ada')->orWhereNull('points')->orderBy('name')));
            self::assertSame([
                'Ada',
                'Bob',
                'Cid',
                'Dee',
            ], self::names($members->where('name', 'Bob')->orWhereNotNull('points')->orderBy('name')));
            self::assertSame([
                'Bob',
                'Cid',
            ], self::names($members->whereIn('level', [
                MemberLevel::Premium,
            ])->orderBy('name')));
            self::assertSame([], $members->whereIn('name', [])->get());
            self::assertSame([
                'Cid',
                'Dee',
                'Eve',
            ], self::names($members->whereNotIn('name', [
                'Ada',
                'Bob',
            ])->orderBy('name')));
            self::assertSame(5, $members->whereNotIn('name', [])->count());
            self::assertSame([
                'Bob',
                'Cid',
                'Dee',
            ], self::names($members->whereBetween(
                'joinedAt',
                new DateTimeImmutable('2026-12-02 10:00:00'),
                new DateTimeImmutable('2026-12-04 10:00:00'),
            )->orderBy('joinedAt')));
            self::assertSame([
                'Cid',
                'Dee',
            ], self::names($members->whereRaw('score > ?', [
                2,
            ])->orderBy('name')));
            self::assertSame([
                'Ada',
                'Bob',
                'Cid',
            ], self::names($members->where('name', 'Ada')->orWhereRaw('level = ?', [
                2,
            ])->orderBy('name')));
            self::assertSame([
                'Eve',
                'Dee',
            ], self::names($members->orderByDesc('joinedAt')->limit(2)));
            self::assertSame([
                'Bob',
                'Cid',
            ], self::names($members->orderBy('name')->limit(2)->offset(1)));
            // first() reads one entity, so its offset needs no limit.
            self::assertSame('Bob', $members->orderBy('name')->offset(1)->first()?->name);
            self::assertSame('Eve', $members->orderBy('name', 'desc')->first()?->name);
            // Every building method returned a new query.
            self::assertSame(5, $members->count());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testReadsCountsAndPagesTheEntitiesOfTheIdentityMap(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            self::seed($entities);
            $entities->clear();
            $members = $entities->from(Member::class)->orderBy('name');
            $ada = $entities->find(Member::class, 1);

            self::assertSame($ada, $members->first());
            self::assertSame($ada, $members->get()[0]);
            self::assertSame(2, $members->where('admin', true)->count());
            self::assertTrue($members->where('name', 'Eve')->exists());
            self::assertFalse($members->where('name', 'Zed')->exists());
            self::assertNull($members->where('name', 'Zed')->first());

            try {
                $members->where('name', 'Zed')->firstOrFail();
                self::fail('A query that matches no entity must fail.');
            } catch (EntityNotFoundException $exception) {
                self::assertSame('No ' . Member::class . ' matches the query.', $exception->getMessage());
            }

            $page = $members->paginate(2, 2);

            self::assertSame([
                'Cid',
                'Dee',
            ], array_map(static fn(Member $member): string => $member->name, $page->items));
            self::assertSame(5, $page->total);
            self::assertSame(2, $page->perPage);
            self::assertSame(2, $page->page);
            self::assertSame(3, $page->lastPage());

            $beyond = $members->where('admin', true)->paginate(2, 4);

            self::assertSame([], $beyond->items);
            self::assertSame(2, $beyond->total);
            self::assertSame(1, $beyond->lastPage());
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testRefusesWhatItsColumnsCannotCompare(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $members = $entities->from(Member::class);

            foreach ([
                [
                    static fn(): EntityQuery => $members->where('nickname', 'Ada'),
                    EntityMappingException::class,
                    Member::class . ' maps no column to a property named nickname.',
                ],
                [
                    static fn(): EntityQuery => $members->orderBy('unmapped'),
                    EntityMappingException::class,
                    Member::class . ' maps no column to a property named unmapped.',
                ],
                [
                    static fn(): EntityQuery => $members->whereNull('tags'),
                    EntityMappingException::class,
                    'The JSON column tags cannot be a criterion; select it with SQL instead.',
                ],
                [
                    static fn(): EntityQuery => $members->where('name', null),
                    InvalidEntityArgumentException::class,
                    'A MySQL comparison with null matches no row; use whereNull() or whereNotNull() instead.',
                ],
                [
                    static fn(): EntityQuery => $members->whereIn('name', [
                        'Ada',
                        null,
                    ]),
                    InvalidEntityArgumentException::class,
                    'A MySQL IN condition never matches null; add whereNull() or orWhereNull() for it.',
                ],
                [
                    static fn(): EntityQuery => $members->where('admin', 'yes'),
                    InvalidEntityArgumentException::class,
                    'The criterion for ' . Member::class . '::$admin must be a bool; string was given.',
                ],
                [
                    static fn(): EntityQuery => $members->where(static fn(EntityQuery $query): bool => true),
                    InvalidEntityArgumentException::class,
                    'A condition callback must return the query that it built.',
                ],
                [
                    static fn(): EntityQuery => $members->orderBy('name', 'sideways'),
                    InvalidEntityArgumentException::class,
                    'A MySQL order direction must be ASC or DESC.',
                ],
                [
                    static fn(): EntityQuery => $members->limit(-1),
                    InvalidEntityArgumentException::class,
                    'A MySQL query limit must not be negative.',
                ],
                [
                    static fn(): array => $members->offset(2)->get(),
                    InvalidEntityQueryException::class,
                    'A MySQL query offset needs a limit.',
                ],
                [
                    static fn(): int => $members->offset(2)->count(),
                    InvalidEntityQueryException::class,
                    'A MySQL query offset needs a limit.',
                ],
                [
                    static fn(): bool => $members->offset(2)->exists(),
                    InvalidEntityQueryException::class,
                    'A MySQL query offset needs a limit.',
                ],
                [
                    static fn(): Page => $members->limit(2)->paginate(2),
                    InvalidEntityQueryException::class,
                    'paginate() limits the query itself; leave out limit() and offset().',
                ],
                [
                    static fn(): Page => $members->offset(2)->paginate(2),
                    InvalidEntityQueryException::class,
                    'paginate() limits the query itself; leave out limit() and offset().',
                ],
                [
                    static fn(): Page => $members->paginate(0),
                    InvalidEntityArgumentException::class,
                    'A page size and a page number must be at least 1.',
                ],
                [
                    static fn(): Page => $members->limit(2)->paginate(2, 0),
                    InvalidEntityArgumentException::class,
                    'A page size and a page number must be at least 1.',
                ],
            ] as [$build, $class, $message]) {
                try {
                    /* @var Closure(): mixed $build */
                    $build();
                    self::fail('The query must refuse: ' . $message);
                } catch (Throwable $exception) {
                    self::assertInstanceOf($class, $exception);
                    self::assertInstanceOf(OrmExceptionInterface::class, $exception);
                    self::assertSame($message, $exception->getMessage());
                }
            }

            // A builder error keeps the builder's exception as the previous one.
            try {
                $members->where('name', null);
                self::fail('A comparison with null must be refused.');
            } catch (InvalidEntityArgumentException $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
                self::assertNotInstanceOf(OrmExceptionInterface::class, $exception->getPrevious());
            }

            // What a condition callback throws passes unchanged, also an argument error of PHP's own.
            $cause = new InvalidArgumentException('raised by the callback');

            try {
                $members->where(static fn(EntityQuery $query): EntityQuery => throw $cause);
                self::fail('The callback\'s exception must pass.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($cause, $exception);
            }
        });
    }

    /** @throws Throwable When a statement, a coroutine, or the pool fails */
    public function testPassesTheRefusalOfADatabaseUsedInAnotherCoroutineUnchanged(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            self::seed($entities);
            $admins = $entities->from(Member::class)->where('admin', true);
            $channel = new Channel(1);

            go(static function () use ($admins, $channel): void {
                $failures = [];

                foreach ([
                    static fn(): array => $admins->get(),
                    static fn(): ?object => $admins->first(),
                    static fn(): int => $admins->count(),
                    static fn(): bool => $admins->exists(),
                    static fn(): Page => $admins->paginate(2),
                ] as $run) {
                    try {
                        $run();
                        $failures[] = null;
                    } catch (Throwable $exception) {
                        $failures[] = $exception;
                    }
                }

                $channel->push($failures);
            });
            $failures = $channel->pop(5.0);

            self::assertIsArray($failures);
            self::assertCount(5, $failures);

            foreach ($failures as $failure) {
                // The database's own exception, neither translated nor wrapped.
                self::assertInstanceOf(LogicException::class, $failure);
                self::assertSame(LogicException::class, $failure::class);
                self::assertNotInstanceOf(OrmExceptionInterface::class, $failure);
                self::assertSame(
                    'The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.',
                    $failure->getMessage(),
                );
            }

            self::assertSame(2, $admins->count());
        });
    }

    /** @throws Throwable When a statement, a coroutine, or the pool fails */
    public function testPassesTheRefusalOfADatabaseWhoseCoroutineEndedUnchanged(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            /** @var EntityQuery<Member>|null $kept */
            $kept = null;
            $child = go(static function () use ($entities, &$kept): void {
                $kept = $entities->from(Member::class);
            });

            self::assertIsInt($child);
            self::assertTrue(Coroutine::join([
                $child,
            ], 5.0));
            self::assertInstanceOf(EntityQuery::class, $kept);

            try {
                $kept->get();
                self::fail('A query whose coroutine ended must be refused.');
            } catch (LogicException $exception) {
                self::assertSame(LogicException::class, $exception::class);
                self::assertNotInstanceOf(OrmExceptionInterface::class, $exception);
                self::assertSame('The MySQL session has already finished.', $exception->getMessage());
            }
        });
    }

    /** @throws Throwable When a statement, a coroutine, or the pool fails */
    public function testLocksTheRowsItReadsUntilTheTransactionEnds(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            self::seed($entities);
            $ada = $entities->find(Member::class, 1);
            $probe = static function (string $lock) use ($mysql): ?int {
                $channel = new Channel(1);
                go(static function () use ($mysql, $channel, $lock): void {
                    try {
                        $mysql->get()->select('SELECT id FROM members WHERE id = 1 ' . $lock . ' NOWAIT');
                        $channel->push(null);
                    } catch (MysqlQueryException $exception) {
                        $channel->push($exception->driverCode);
                    } catch (Throwable $exception) {
                        $channel->push($exception);
                    }
                });
                $result = $channel->pop(5.0);

                return $result instanceof Throwable ? throw $result : $result;
            };

            $mysql->get()->transaction(static function () use ($entities, $ada, $probe): void {
                self::assertSame($ada, $entities->from(Member::class)->where('name', 'Ada')->sharedLock()->first());
                self::assertNull($probe('FOR SHARE'));
                self::assertSame(3572, $probe('FOR UPDATE'));
            });
            self::assertNull($probe('FOR UPDATE'));

            $mysql->get()->transaction(static function (Database $database) use ($entities, $ada, $probe): void {
                self::assertSame([
                    $ada,
                ], $entities->from(Member::class)->where('name', 'Ada')->lockForUpdate()->get());
                self::assertSame(3572, $probe('FOR SHARE'));
                self::assertTrue($database->inTransaction());
            });
            self::assertNull($probe('FOR SHARE'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testARepositoryReadsTheEntitiesOfItsClass(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            self::seed($entities);
            $members = $entities->repository(Member::class);
            $ada = $members->find(1);

            self::assertInstanceOf(Member::class, $ada);
            self::assertSame($ada, $members->findOrFail('1'));
            self::assertNull($members->find(9));
            self::assertSame($ada, $members->findOneBy([
                'admin' => true,
            ], [
                'name' => 'ASC',
            ]));
            self::assertSame([
                'Cid',
                'Bob',
            ], array_map(static fn(Member $member): string => $member->name, $members->findBy([
                'level' => MemberLevel::Premium,
            ], [
                'name' => 'DESC',
            ], 2)));
            self::assertSame([
                'Dee',
            ], array_map(static fn(Member $member): string => $member->name, $members->findBy([], [
                'name' => 'ASC',
            ], 1, 3)));
            self::assertSame(3, $members->count([
                'level' => MemberLevel::Basic,
            ]));
            self::assertSame(5, $members->count());
            self::assertSame([
                'Bob',
                'Eve',
            ], self::names($members->query()->whereNull('points')->orderBy('name')));

            try {
                $members->findOrFail(9);
                self::fail('A missing id must fail.');
            } catch (EntityNotFoundException $exception) {
                self::assertSame('No ' . Member::class . ' has the id 9.', $exception->getMessage());
            }

            try {
                $entities->repository(Setting::class)->findOrFail('theme');
                self::fail('A missing id must fail.');
            } catch (EntityNotFoundException $exception) {
                self::assertSame('No ' . Setting::class . ' has the id "theme".', $exception->getMessage());
            }
        });
    }

    /**
     * @param EntityQuery<Member> $query
     *
     * @return list<string>
     *
     * @throws Throwable When the query fails
     */
    private static function names(EntityQuery $query): array
    {
        return array_map(static fn(Member $member): string => $member->name, $query->get());
    }

    /** @throws Throwable When a statement fails */
    private static function seed(EntityManager $entities): void
    {
        foreach ([
            [
                'Ada',
                1.5,
                true,
                MemberStatus::Active,
                MemberLevel::Basic,
            ],
            [
                'Bob',
                null,
                false,
                MemberStatus::Blocked,
                MemberLevel::Premium,
            ],
            [
                'Cid',
                3.0,
                false,
                MemberStatus::Active,
                MemberLevel::Premium,
            ],
            [
                'Dee',
                4.5,
                true,
                MemberStatus::Active,
                MemberLevel::Basic,
            ],
            [
                'Eve',
                null,
                false,
                MemberStatus::Active,
                MemberLevel::Basic,
            ],
        ] as $day => [$name, $points, $admin, $status, $level]) {
            $member = new Member();
            $member->name = $name;
            $member->points = $points;
            $member->admin = $admin;
            $member->status = $status;
            $member->level = $level;
            $member->joinedAt = new DateTimeImmutable('2026-12-0' . ($day + 1) . ' 10:00:00');
            $entities->insert($member);
        }
    }
}
