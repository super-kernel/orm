<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\HasOne;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Tests\Fixture\Entity\Book;
use SuperKernel\Orm\Tests\Fixture\Entity\Chapter;

#[Table('authors')]
final class HasOneOfAnotherClass
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[HasOne(Book::class, foreignKey: 'authorId')]
    public ?Chapter $book;
}
