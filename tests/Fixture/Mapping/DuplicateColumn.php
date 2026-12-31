<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('entities')]
final class DuplicateColumn
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $name;

    #[Column('name')]
    public string $title;
}
