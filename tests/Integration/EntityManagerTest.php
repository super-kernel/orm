<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use DateTimeImmutable;
use ReflectionProperty;
use RuntimeException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Tests\Fixture\Entity\ArchivedNote;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Orm\Tests\Fixture\Entity\Setting;
use SuperKernel\Orm\Tests\Fixture\Entity\Token;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use SuperKernel\Orm\Tests\Support\MysqlServer;
use Throwable;

use function array_map;

final class EntityManagerTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testStoresFindsChangesAndRemovesEntities(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::member('Ada');
            $ada->admin = true;
            $ada->tags = [
                'team' => 'core',
            ];
            $entities->save($ada);
            $grace = self::member('Grace');
            $grace->level = MemberLevel::Premium;
            $entities->insert($grace);
            $linus = self::member('Linus');
            $linus->points = 0.1 + 0.2;
            $entities->save($linus);

            self::assertSame([
                1,
                2,
                3,
            ], [
                $ada->id,
                $grace->id,
                $linus->id,
            ]);

            self::assertSame($ada, $entities->find(Member::class, 1));

            // Forgetting the coroutine's entities makes find() read the row into a new object.
            $entities->clear();
            $found = $entities->find(Member::class, 1);
            self::assertInstanceOf(Member::class, $found);
            self::assertNotSame($ada, $found);
            self::assertSame('Ada', $found->name);
            self::assertTrue($found->admin);
            self::assertNull($found->points);
            self::assertSame('2026-12-01 10:00:00.250000', $found->joinedAt->format('Y-m-d H:i:s.u'));
            self::assertSame(MemberStatus::Active, $found->status);
            self::assertSame(MemberLevel::Basic, $found->level);
            self::assertSame([
                'team' => 'core',
            ], $found->tags);

            $found->points = 9.5;
            $found->status = MemberStatus::Blocked;
            $entities->save($found);

            self::assertSame(9.5, $entities->find(Member::class, 1)?->points);
            self::assertSame(1, $entities->count(Member::class, [
                'status' => MemberStatus::Blocked,
            ]));
            self::assertSame(MemberLevel::Premium, $entities->findOneBy(Member::class, [
                'name' => 'Grace',
            ])?->level);
            self::assertSame(0.30000000000000004, $entities->findOneBy(Member::class, [
                'name' => 'Linus',
            ])?->points);
            self::assertSame([
                'Linus',
                'Grace',
            ], self::names($entities->findBy(Member::class, [
                'id' => [
                    2,
                    3,
                ],
            ], [
                'name' => 'DESC',
            ])));
            self::assertSame([
                'Grace',
            ], self::names($entities->findBy(Member::class, [], [
                'id' => 'ASC',
            ], 1, 1)));

            $entities->delete($grace);

            self::assertNull($entities->find(Member::class, 2));
            self::assertSame(2, $entities->count(Member::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testHydratesTheRowsOfSql(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $entities->insert(self::member('Ada'));
            $entities->clear();

            $members = $entities->query(Member::class, 'SELECT id, name FROM members WHERE name = ?', [
                'Ada',
            ]);

            self::assertCount(1, $members);
            self::assertSame('Ada', $members[0]->name);
            self::assertFalse(new ReflectionProperty(Member::class, 'joinedAt')->isInitialized($members[0]));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testEntityWritesTakePartInTheCoroutineTransaction(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $cause = new RuntimeException('roll back');

            try {
                $mysql->get()->transaction(static function () use ($entities, $cause): never {
                    $entities->insert(self::member('Rolled back'));

                    throw $cause;
                });
                self::fail('transaction() must rethrow the failure of its callback.');
            } catch (RuntimeException $exception) {
                self::assertSame($cause, $exception);
            }

            self::assertSame(0, $entities->count(Member::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnEntityReadWithoutAllItsColumnsUpdatesOnlyWhatChanged(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::member('Ada');
            $ada->admin = true;
            $ada->status = MemberStatus::Blocked;
            $entities->insert($ada);
            $entities->clear();
            [$partial] = $entities->query(Member::class, 'SELECT id, name FROM members WHERE id = ?', [
                $ada->id,
            ]);
            self::assertInstanceOf(Member::class, $partial);
            self::assertNotSame($ada, $partial);
            // The columns that the row lacked keep their defaults, which an update leaves out unless they change.
            self::assertSame(MemberStatus::Active, $partial->status);
            $partial->name = 'Ada Lovelace';
            $entities->save($partial);
            // A partial entity does not become the entity of its row, so find() reads the row.
            $entities->clear();
            $found = $entities->find(Member::class, $ada->id);

            self::assertNotSame($partial, $found);
            self::assertSame('Ada Lovelace', $found?->name);
            self::assertTrue($found->admin);
            self::assertSame(MemberStatus::Blocked, $found->status);

            // A column that the row lacked is written once its property changes from what it held.
            $partial->points = 2.5;
            $entities->save($partial);
            $entities->refresh($found);

            self::assertSame(2.5, $found->points);
            self::assertTrue($found->admin);

            $entities->delete($partial);

            self::assertSame(0, $entities->count(Member::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testCriteriaMatchOnlyWhatTheirColumnsHold(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $entities->insert(self::member('Ada'));

            // MySQL would compare the names as numbers with 0 and match every name that starts with a letter.
            self::assertNull($entities->findOneBy(Member::class, [
                'name' => 0,
            ]));

            try {
                $entities->find(Member::class, '1abc');
                self::fail('An id that MySQL would convert must be refused.');
            } catch (OrmExceptionInterface $exception) {
                self::assertInstanceOf(InvalidEntityArgumentException::class, $exception);
                self::assertSame(
                    'The criterion for ' . Member::class . '::$id must be an int or its digits; string was given.',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testANullInAListMatchesRowsWithoutAValue(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $ada = self::member('Ada');
            $ada->points = 9.5;
            $entities->insert($ada);
            $entities->insert(self::member('Grace'));
            $linus = self::member('Linus');
            $linus->points = 1.5;
            $entities->insert($linus);

            self::assertSame([
                'Ada',
                'Grace',
            ], self::names($entities->findBy(Member::class, [
                'points' => [
                    9.5,
                    null,
                ],
            ], [
                'id' => 'ASC',
            ])));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testExchangesDatesInTheTimeZoneOfTheItem(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $member = self::member('Ada');
            // 2025-12-01 10:00:00 UTC, which the item's zone writes as 18:00.
            $member->joinedAt = new DateTimeImmutable('@1764583200');
            $entities->insert($member);

            self::assertSame('2025-12-01 18:00:00.000000', $mysql->get()->scalar(
                'SELECT joined_at FROM members WHERE id = ?',
                [
                    $member->id,
                ],
            ));

            $entities->clear();
            $found = $entities->find(Member::class, $member->id);

            self::assertInstanceOf(Member::class, $found);
            self::assertSame(1764583200, $found->joinedAt->getTimestamp());
            self::assertSame('+08:00', $found->joinedAt->getTimezone()->getName());
        }, MysqlServer::config(timezone: '+08:00'));
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testANamedItemServesTheEntitiesThatNameIt(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $note = new ArchivedNote();
            $note->text = 'kept';
            $default = $mysql->get();
            $default->beginTransaction();
            $entities->insert($note);
            $default->rollBack();

            self::assertNotNull($note->id);
            self::assertSame('kept', $entities->find(ArchivedNote::class, $note->id)?->text);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnIdThatMysqlDoesNotGenerateIsWrittenExplicitly(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $setting = new Setting();
            $setting->key = 'theme';
            $setting->value = 'light';
            $entities->insert($setting);
            $setting->value = 'dark';
            $entities->update($setting);

            self::assertSame('dark', $entities->find(Setting::class, 'theme')?->value);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAGeneratedIdThatAutoIncrementDoesNotFillIsReported(): void
    {
        $this->withEntities(static function (EntityManager $entities): void {
            $token = new Token();
            $token->label = 'api';

            try {
                $entities->insert($token);
                self::fail('A column default is no AUTO_INCREMENT value.');
            } catch (EntityMappingException $exception) {
                self::assertSame(
                    'MySQL generated no AUTO_INCREMENT value for the ' . Token::class . ' row; an id without'
                    . ' AUTO_INCREMENT needs #[Id(generated: false)] and a value before insert().',
                    $exception->getMessage(),
                );
            }
        });
    }

    private static function member(string $name): Member
    {
        $member = new Member();
        $member->name = $name;
        $member->joinedAt = new DateTimeImmutable('2026-12-01 10:00:00.250000');

        return $member;
    }

    /**
     * @param list<Member> $members
     *
     * @return list<string>
     */
    private static function names(array $members): array
    {
        return array_map(static fn(Member $member): string => $member->name, $members);
    }
}
