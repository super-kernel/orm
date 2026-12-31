<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\ActiveRecord;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\HasMany;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Model;

#[Table('authors')]
final class Writer extends Model
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $name;

    /** @var list<Novel> */
    #[HasMany(Novel::class, foreignKey: 'writerId')]
    public array $novels;
}
