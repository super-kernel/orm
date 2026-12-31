<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use stdClass;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('entities')]
final class ColumnTypeWithoutInterface
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column(type: stdClass::class)]
    public mixed $value;
}
