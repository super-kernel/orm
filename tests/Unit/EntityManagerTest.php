<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionException;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Backend\MysqlBackend;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Fixture\Entity\Setting;
use SuperKernel\Orm\Tests\Fixture\Mapping\NotAnEntity;
use SuperKernel\Orm\Tests\Fixture\Mapping\PromotedReadonlyId;
use SuperKernel\Reflector\Reflector;
use SuperKernel\Testing\TestContainer;
use Throwable;

/** Covers what the entity manager refuses before it borrows a database. */
final class EntityManagerTest extends TestCase
{
    /** @throws Throwable When the lookup fails otherwise */
    public function testRefusesAClassThatIsNoEntity(): void
    {
        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(NotAnEntity::class . ' is not an entity: it declares no ' . Table::class . '.');

        $this->entities()->find(NotAnEntity::class, 1);
    }

    /** @throws Throwable When saving fails otherwise */
    public function testSavesOnlyAnEntityWhoseIdMysqlGenerates(): void
    {
        $setting = new Setting();
        $setting->key = 'theme';
        $setting->value = 'dark';

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(
            Setting::class . ' has an id that MySQL does not generate; use insert() or update() for it.',
        );

        $this->entities()->save($setting);
    }

    /** @throws Throwable When updating or deleting fails otherwise */
    public function testUpdatesAndDeletesOnlyAnEntityWithAnId(): void
    {
        $entities = $this->entities();

        foreach ([
            'update' => $entities->update(...),
            'delete' => $entities->delete(...),
        ] as $operation => $write) {
            try {
                $write(new Member());
                self::fail('Writing a row needs the id of the entity.');
            } catch (EntityMappingException $exception) {
                self::assertSame(
                    'The ' . Member::class . ' to ' . $operation . ' has no id.',
                    $exception->getMessage(),
                );
            }
        }
    }

    /** @throws Throwable When inserting fails otherwise */
    public function testInsertsOnlyAnEntityWhoseColumnsAreInitialized(): void
    {
        $member = new Member();
        $member->name = 'Ada';

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(Member::class . '::$joinedAt must be initialized before its row is written.');

        $this->entities()->insert($member);
    }

    /** @throws Throwable When inserting fails otherwise */
    public function testRefusesAReadonlyGeneratedIdThatAlreadyHoldsNullBeforeInserting(): void
    {
        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(
            PromotedReadonlyId::class . '::$id is a readonly generated id that already holds null; leave it'
            . ' uninitialized until insert().',
        );

        $this->entities()->insert(new PromotedReadonlyId());
    }

    /**
     * Builds a manager whose items are absent, so any borrowing fails visibly.
     *
     * @throws ReflectionException When the test container cannot be created
     */
    private function entities(): EntityManager
    {
        $loader = new MysqlOptionLoader(new ConfigurationRegistry([]));

        return new EntityManager(
            new MysqlBackend(new MysqlFactory(new MysqlPool(), $loader)),
            new Reflector(),
            TestContainer::create([]),
        );
    }
}
