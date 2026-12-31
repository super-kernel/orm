<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use DateTimeImmutable;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Attribute\UpdatedAt;

#[Table('entities')]
final class ReadonlyUpdatedAt
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    #[UpdatedAt]
    public readonly DateTimeImmutable $updatedAt;
}
