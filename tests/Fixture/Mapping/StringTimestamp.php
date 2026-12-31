<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Attribute\UpdatedAt;

#[Table('entities')]
final class StringTimestamp
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    #[UpdatedAt]
    public ?string $updatedAt = null;
}
