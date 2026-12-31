<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('chapters')]
final class Chapter
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('book_id')]
    public int $bookId;

    #[Column]
    public string $title;

    /**
     * A load sets the private relation by reflection.
     *
     * @noinspection PhpPropertyOnlyWrittenInspection
     */
    #[BelongsTo(Book::class, foreignKey: 'bookId')]
    private ?Book $book;

    public function book(): ?Book
    {
        return $this->book;
    }
}
