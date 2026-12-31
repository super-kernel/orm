<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('entities')]
final class PlainNameColumn
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('first name')]
    public string $firstName;
}
