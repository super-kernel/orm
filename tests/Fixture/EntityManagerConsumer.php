<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture;

use SuperKernel\Orm\EntityManager;

final readonly class EntityManagerConsumer
{
    public function __construct(public EntityManager $entities)
    {
    }
}
