<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\HasMany;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Tests\Fixture\Entity\Book;

#[Table('authors')]
final class ReadonlyRelation
{
    #[Id]
    #[Column]
    public ?int $id = null;

    /** @var list<Book> */
    #[HasMany(Book::class, foreignKey: 'authorId')]
    public readonly array $books;
}
