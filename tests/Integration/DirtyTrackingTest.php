<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\EntityQuery;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Tests\Fixture\Entity\Account;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Orm\Tests\Fixture\Entity\Setting;
use SuperKernel\Orm\Tests\Fixture\Type\Money;
use SuperKernel\Orm\Tests\Fixture\Type\MoneyType;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use SuperKernel\Orm\Tests\Support\MysqlServer;
use Throwable;

use function time;

/** Covers the snapshots that let an update write only changed columns, timestamps, and custom column types. */
final class DirtyTrackingTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testAnUpdateWritesOnlyTheColumnsThatChanged(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $ada = new Member();
            $ada->name = 'Ada';
            $ada->joinedAt = new DateTimeImmutable('2026-12-01 10:00:00');
            $entities->insert($ada);
            $entities->clear();
            $member = $entities->find(Member::class, 1);
            self::assertInstanceOf(Member::class, $member);

            // Another writer changes a column that this entity read; the update leaves it alone.
            $mysql->get()->execute("UPDATE members SET admin = 1, status = 'blocked' WHERE id = 1");
            $member->name = 'Ada Lovelace';
            $updates = self::updates($mysql);
            $entities->save($member);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertSame([
                'name'   => 'Ada Lovelace',
                'admin'  => 1,
                'status' => 'blocked',
            ], $mysql->get()->selectOne('SELECT name, admin, status FROM members WHERE id = 1'));

            // Nothing changed since that update, so saving runs no statement.
            $entities->save($member);
            $entities->update($member);

            self::assertSame($updates + 1, self::updates($mysql));

            // Setting the value that the entity last wrote is no change either.
            $member->name = 'Ada Lovelace';
            $entities->save($member);

            self::assertSame($updates + 1, self::updates($mysql));

            // Changes count from what the entity last read or wrote, not from the row: the status it read is no
            // change, although the other writer replaced it.
            $member->status = MemberStatus::Active;
            $entities->save($member);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertSame('blocked', $mysql->get()->scalar('SELECT status FROM members WHERE id = 1'));

            // A column that the entity changes is written over the other writer's value.
            $mysql->get()->execute("UPDATE members SET name = 'Grace' WHERE id = 1");
            $member->name = 'Ada King';
            $entities->save($member);

            self::assertSame($updates + 3, self::updates($mysql));
            self::assertSame('Ada King', $mysql->get()->scalar('SELECT name FROM members WHERE id = 1'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAnEntityThatWasNeitherReadNorWrittenUpdatesEveryColumn(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $mysql->get()->execute("INSERT INTO accounts (owner, balance) VALUES ('Ada', 500)");
            $account = new Account();
            $account->id = 1;
            $account->owner = 'Ada Lovelace';
            $updates = self::updates($mysql);
            $entities->update($account);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertSame([
                'owner'   => 'Ada Lovelace',
                'balance' => null,
            ], $mysql->get()->selectOne('SELECT owner, balance FROM accounts WHERE id = 1'));

            // The update took a snapshot, so the next one writes only what changed.
            $mysql->get()->execute('UPDATE accounts SET balance = 700 WHERE id = 1');
            $account->owner = 'Ada King';
            $entities->update($account);

            self::assertSame([
                'owner'   => 'Ada King',
                'balance' => 700,
            ], $mysql->get()->selectOne('SELECT owner, balance FROM accounts WHERE id = 1'));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testSaveUpdatesALoadedEntityWhoseIdMysqlDoesNotGenerate(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $mysql->get()->execute("INSERT INTO settings (setting_key, value) VALUES ('theme', 'dark')");
            $setting = $entities->find(Setting::class, 'theme');
            self::assertInstanceOf(Setting::class, $setting);
            $setting->value = 'light';
            $updates = self::updates($mysql);
            $entities->save($setting);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertSame('light', $mysql->get()->scalar("SELECT value FROM settings WHERE setting_key = 'theme'"));
            self::assertSame(1, $entities->count(Setting::class));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testTimestampsTakeTheCurrentSecondOnInsertAndOnAnUpdateThatWritesAColumn(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $before = time();
            $account = new Account();
            $account->owner = 'Ada';
            $entities->insert($account);
            $createdAt = $account->createdAt;

            self::assertInstanceOf(DateTimeImmutable::class, $createdAt);
            self::assertSame($createdAt, $account->updatedAt);
            self::assertSame('Asia/Tokyo', $createdAt->getTimezone()->getName());
            self::assertSame('000000', $createdAt->format('u'));
            self::assertGreaterThanOrEqual($before, $createdAt->getTimestamp());
            self::assertLessThanOrEqual(time(), $createdAt->getTimestamp());
            self::assertSame([
                'created_at' => $createdAt->format('Y-m-d H:i:s'),
                'updated_at' => $createdAt->format('Y-m-d H:i:s'),
            ], $mysql->get()->selectOne('SELECT created_at, updated_at FROM accounts WHERE id = 1'));

            // A date that the entity already holds is kept on insert.
            $kept = new DateTimeImmutable('2026-01-02 03:04:05', $createdAt->getTimezone());
            $other = new Account();
            $other->owner = 'Grace';
            $other->createdAt = $kept;
            $entities->insert($other);

            self::assertSame($kept, $other->createdAt);
            self::assertGreaterThanOrEqual($before, $other->updatedAt?->getTimestamp());

            // An update that writes another column moves UpdatedAt, and leaves CreatedAt.
            $old = new DateTimeImmutable('2000-01-01 00:00:00', $createdAt->getTimezone());
            $mysql->get()->execute(
                "UPDATE accounts SET created_at = '2000-01-01 00:00:00', updated_at = '2000-01-01 00:00:00'",
            );
            $entities->refresh($account);

            self::assertEquals($old, $account->updatedAt);

            $updates = self::updates($mysql);
            $entities->save($account);

            self::assertSame($updates, self::updates($mysql));

            $account->owner = 'Ada Lovelace';
            $entities->save($account);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertEquals($old, $account->createdAt);
            self::assertGreaterThanOrEqual($before, $account->updatedAt?->getTimestamp());
            self::assertSame([
                'created_at' => '2000-01-01 00:00:00',
                'updated_at' => $account->updatedAt?->format('Y-m-d H:i:s'),
            ], $mysql->get()->selectOne('SELECT created_at, updated_at FROM accounts WHERE id = 1'));

            // An UpdatedAt that the application changed itself is written as it is.
            $account->owner = 'Ada King';
            $account->updatedAt = $old;
            $entities->save($account);

            self::assertSame($old, $account->updatedAt);
            self::assertSame('2000-01-01 00:00:00', $mysql->get()->scalar(
                'SELECT updated_at FROM accounts WHERE id = 1',
            ));
        }, MysqlServer::config('Asia/Tokyo'));
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testAColumnTypeConvertsValuesBothWaysAndCriteria(): void
    {
        $this->withEntities(static function (
            EntityManager      $entities,
            MysqlFactory       $mysql,
            ContainerInterface $container,
        ): void {
            $account = new Account();
            $account->owner = 'Ada';
            $account->balance = new Money(1250);
            $entities->insert($account);

            self::assertSame(1250, $mysql->get()->scalar('SELECT balance FROM accounts WHERE id = 1'));

            $entities->clear();
            $read = $entities->find(Account::class, 1);
            $type = $container->get(MoneyType::class);

            self::assertInstanceOf(Account::class, $read);
            self::assertEquals(new Money(1250), $read->balance);
            self::assertInstanceOf(MoneyType::class, $type);
            self::assertSame([
                'balance balance Europe/Berlin',
            ], $type->contexts);
            self::assertSame($read, $entities->findOneBy(Account::class, [
                'balance' => new Money(1250),
            ]));
            self::assertSame($read, $entities->from(Account::class)->where('balance', '>', 1000)->first());
            self::assertSame(0, $entities->count(Account::class, [
                'balance' => 1,
            ]));
            self::assertSame(0, $entities->count(Account::class, [
                'balance' => null,
            ]));

            // An equal value is no change; the snapshot compares what the type writes.
            $read->balance = new Money(1250);
            $updates = self::updates($mysql);
            $entities->save($read);

            self::assertSame($updates, self::updates($mysql));

            $read->balance = new Money(99);
            $entities->save($read);

            self::assertSame($updates + 1, self::updates($mysql));
            self::assertSame(99, $mysql->get()->scalar('SELECT balance FROM accounts WHERE id = 1'));

            // Null never reaches the type.
            $read->balance = null;
            $entities->save($read);

            self::assertNull($mysql->get()->scalar('SELECT balance FROM accounts WHERE id = 1'));
            self::assertSame($read, $entities->findOneBy(Account::class, [
                'balance' => null,
            ]));

            // The type's own exception passes unchanged.
            try {
                $entities->findBy(Account::class, [
                    'balance' => 'many',
                ]);
                self::fail('A criterion that the type refuses must fail.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotInstanceOf(OrmExceptionInterface::class, $exception);
                self::assertSame('The criterion for balance must be Money or cents.', $exception->getMessage());
            }

            // Also from inside a condition group of an entity query.
            try {
                $entities->from(Account::class)
                    ->where(static fn(EntityQuery $query): EntityQuery => $query->where('balance', 'many'))
                    ->get();
                self::fail('A criterion that the type refuses must fail.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotInstanceOf(OrmExceptionInterface::class, $exception);
                self::assertSame('The criterion for balance must be Money or cents.', $exception->getMessage());
            }
        }, MysqlServer::config('Europe/Berlin'));
    }
}
