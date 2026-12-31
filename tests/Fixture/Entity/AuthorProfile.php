<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('author_profiles')]
final class AuthorProfile
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('author_code')]
    public string $authorCode;

    #[Column]
    public string $bio;

    #[BelongsTo(Author::class, foreignKey: 'authorCode', ownerKey: 'code')]
    public ?Author $author;
}
