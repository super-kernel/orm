<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('books')]
final class RelationToNonEntity
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[BelongsTo(NotAnEntity::class, foreignKey: 'id')]
    public ?NotAnEntity $owner;
}
