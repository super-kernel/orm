<?php

declare(strict_types=1);

namespace SuperKernel\Orm\ActiveRecord;

use Psr\Container\ContainerExceptionInterface;
use SuperKernel\Context\ApplicationContext;
use SuperKernel\Context\Exception\ContainerInitializationException;
use SuperKernel\Context\Exception\ContainerNotSetException;
use SuperKernel\Orm\EntityManager;

/**
 * Finds the entity manager of the application container that is set when it is asked, keeping none.
 *
 * @internal
 */
final class EntityManagerResolver
{
    /**
     * @return EntityManager The entity manager of the application container
     *
     * @throws ContainerNotSetException         When no container is set and super-kernel/di is not installed
     * @throws ContainerInitializationException When no container is set and super-kernel/di cannot create one
     * @throws ContainerExceptionInterface      When the container cannot provide the entity manager
     */
    public static function resolve(): EntityManager
    {
        return ApplicationContext::getContainer()->get(EntityManager::class);
    }
}
