<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\ActiveRecord;

use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Model;

#[Table('books')]
final class Novel extends Model
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('author_id')]
    public ?int $writerId = null;

    #[Column]
    public string $title;

    #[BelongsTo(Writer::class, foreignKey: 'writerId')]
    public ?Writer $writer;
}
