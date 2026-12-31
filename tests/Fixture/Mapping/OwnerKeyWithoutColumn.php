<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Tests\Fixture\Entity\Author;

#[Table('books')]
final class OwnerKeyWithoutColumn
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('author_id')]
    public ?int $authorId = null;

    #[BelongsTo(Author::class, foreignKey: 'authorId', ownerKey: 'books')]
    public ?Author $author;
}
