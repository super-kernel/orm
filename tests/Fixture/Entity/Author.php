<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\HasMany;
use SuperKernel\Orm\Attribute\HasOne;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('authors')]
final class Author
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $name;

    #[Column]
    public ?string $code = null;

    /** @var list<Book> */
    #[HasMany(Book::class, foreignKey: 'authorId')]
    public array $books;

    #[HasOne(AuthorProfile::class, foreignKey: 'authorCode', ownerKey: 'code')]
    public ?AuthorProfile $profile;
}
