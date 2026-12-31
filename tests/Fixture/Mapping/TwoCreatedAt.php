<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use DateTimeImmutable;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\CreatedAt;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('entities')]
final class TwoCreatedAt
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    #[CreatedAt]
    public ?DateTimeImmutable $createdAt = null;

    #[Column]
    #[CreatedAt]
    public ?DateTimeImmutable $insertedAt = null;
}
