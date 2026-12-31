<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SuperKernel;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Tests\Fixture\EntityManagerConsumer;
use SuperKernel\Orm\Tests\Fixture\SingleMysqlConfiguration;
use SuperKernel\Testing\TestContainer;
use Throwable;

final class EntityManagerInjectionTest extends TestCase
{
    /** @throws Throwable When the container graph fails */
    public function testTheEntityManagerIsInjectedWithoutLoadingItemsOrOpeningAConnection(): void
    {
        $container = TestContainer::create([
            SuperKernel\Config\Provider\ConfigProvider::class,
            SuperKernel\Mysql\Factory\MysqlFactory::class,
            SuperKernel\Mysql\Pool\MysqlPool::class,
            SuperKernel\Orm\Backend\MysqlBackend::class,
            SuperKernel\Orm\EntityManager::class,
            SuperKernel\Orm\Tests\Fixture\SingleMysqlConfiguration::class,
        ]);
        $source = $container->get(SingleMysqlConfiguration::class);
        self::assertInstanceOf(SingleMysqlConfiguration::class, $source);
        $consumer = $container->get(EntityManagerConsumer::class);
        self::assertInstanceOf(EntityManagerConsumer::class, $consumer);

        self::assertSame($consumer->entities, $container->get(EntityManager::class));
        self::assertSame(0, $source->calls);
    }
}
