<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\HasMany;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('books')]
final class Book
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('author_id')]
    public ?int $authorId = null;

    #[Column]
    public string $title;

    #[Column]
    public bool $published = false;

    #[BelongsTo(Author::class, foreignKey: 'authorId')]
    public ?Author $author;

    /** @var list<Chapter> */
    #[HasMany(Chapter::class, foreignKey: 'bookId')]
    public array $chapters;
}
