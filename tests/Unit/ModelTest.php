<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use SuperKernel\Context\ApplicationContext;
use SuperKernel\Context\Exception\ContainerInitializationException;
use SuperKernel\Context\Exception\ContainerNotSetException;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Orm\ActiveRecord\EntityManagerResolver;
use SuperKernel\Orm\Backend\MysqlBackend;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\EntityQuery;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Model;
use SuperKernel\Orm\Tests\Fixture\ActiveRecord\Novel;
use SuperKernel\Orm\Tests\Fixture\ActiveRecord\Preference;
use SuperKernel\Orm\Tests\Fixture\ActiveRecord\Writer;
use SuperKernel\Orm\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Orm\Tests\Fixture\CountingContainer;
use SuperKernel\Reflector\Reflector;
use SuperKernel\Testing\TestContainer;
use Throwable;

use function array_map;
use function array_slice;
use function sort;
use function var_export;

/** Covers what Model holds, which methods it offers, and how each call finds its entity manager, without a server. */
final class ModelTest extends TestCase
{
    /** @throws ReflectionException When a class cannot be reflected */
    public function testModelAndItsEntitiesHoldNoStaticProperty(): void
    {
        self::assertSame([], new ReflectionClass(Model::class)->getProperties());

        foreach ([
            EntityManagerResolver::class,
            Writer::class,
            Novel::class,
            Preference::class,
        ] as $class) {
            self::assertSame([], new ReflectionClass($class)->getProperties(ReflectionProperty::IS_STATIC), $class);
        }
    }

    /** @throws ReflectionException When a method cannot be reflected */
    public function testOffersFinalStaticMethodsForTheClassAndFinalInstanceMethodsForTheEntity(): void
    {
        $class = new ReflectionClass(Model::class);
        $static = [];
        $instance = [];

        self::assertTrue($class->isAbstract());
        self::assertNull($class->getConstructor());

        foreach ($class->getMethods() as $method) {
            self::assertTrue($method->isPublic(), $method->getName());
            self::assertTrue($method->isFinal(), $method->getName());

            if ($method->isStatic()) {
                $static[] = $method->getName();
            } else {
                $instance[] = $method->getName();
            }
        }

        sort($static);
        sort($instance);

        self::assertSame([
            'count',
            'find',
            'findBy',
            'findOneBy',
            'findOrFail',
            'query',
            'transaction',
        ], $static);
        self::assertSame([
            'delete',
            'detach',
            'insert',
            'isDirty',
            'isLoaded',
            'load',
            'refresh',
            'save',
            'update',
        ], $instance);

        // Each method takes the parameters of the EntityManager method that it calls, without the class or entity.
        foreach ([
            ...$static,
            ...$instance,
        ] as $name) {
            $target = new ReflectionMethod(EntityManager::class, 'query' === $name ? 'from' : $name);
            $parameters = $target->getParameters();
            $own = array_map(self::describe(...), $class->getMethod($name)->getParameters());

            self::assertSame(array_map(self::describe(...), array_slice($parameters, 1)), $own, $name);
        }
    }

    /**
     * Runs in its own process, so that the containers it sets stay out of every other test.
     *
     * @throws Throwable When the test fails otherwise
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTakesTheEntityManagerOfTheContainerThatIsSetAtEachCall(): void
    {
        $first = new CountingContainer([
            EntityManager::class => self::entities(),
        ]);
        $second = new CountingContainer([
            EntityManager::class => self::entities(),
        ]);

        ApplicationContext::setContainer($first);
        self::assertDeleteRefused();
        self::assertSame([
            EntityManager::class => 1,
        ], $first->gets);

        ApplicationContext::setContainer($second);
        self::assertDeleteRefused();
        self::assertDeleteRefused();
        self::assertSame([
            EntityManager::class => 1,
        ], $first->gets);
        self::assertSame([
            EntityManager::class => 2,
        ], $second->gets);

        // Setting the first container again restores it from the next call on.
        ApplicationContext::setContainer($first);
        self::assertDeleteRefused();
        self::assertSame([
            EntityManager::class => 2,
        ], $first->gets);
        self::assertSame([
            EntityManager::class => 2,
        ], $second->gets);
    }

    /**
     * Runs in its own process, where no test has set a container yet.
     *
     * @throws Throwable When the test fails otherwise
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRaisesApplicationContextsOwnExceptionBeforeAContainerExists(): void
    {
        $exceptions = [];

        foreach ([
            static fn(): ?Writer => Writer::find(1),
            static fn(): EntityQuery => Writer::query(),
            static function (): void {
                new Writer()->save();
            },
        ] as $call) {
            try {
                $call();
                self::fail('A call before a container exists must fail.');
            } catch (ContainerInitializationException|ContainerNotSetException $exception) {
                $exceptions[] = $exception;
            }
        }

        try {
            ApplicationContext::getContainer();
            self::fail('ApplicationContext created a container, so no call before a container could be tested.');
        } catch (ContainerInitializationException|ContainerNotSetException $expected) {
        }

        foreach ($exceptions as $exception) {
            self::assertSame($expected::class, $exception::class);
            self::assertSame($expected->getMessage(), $exception->getMessage());
        }
    }

    /** @throws Throwable When the call fails otherwise */
    private static function assertDeleteRefused(): void
    {
        try {
            new Writer()->delete();
            self::fail('Deleting needs the id of the entity.');
        } catch (EntityMappingException $exception) {
            self::assertSame('The ' . Writer::class . ' to delete has no id.', $exception->getMessage());
        }
    }

    private static function describe(ReflectionParameter $parameter): string
    {
        return $parameter->getName() . ':' . $parameter->getType() . ($parameter->isVariadic() ? '...' : '')
            . ($parameter->isDefaultValueAvailable() ? '=' . var_export($parameter->getDefaultValue(), true) : '');
    }

    /** @throws ReflectionException When the container cannot collect its classes */
    private static function entities(): EntityManager
    {
        $mysql = new MysqlFactory(new MysqlPool(), new MysqlOptionLoader(new ConfigurationRegistry([])));

        return new EntityManager(new MysqlBackend($mysql), new Reflector(), TestContainer::create([]));
    }
}
