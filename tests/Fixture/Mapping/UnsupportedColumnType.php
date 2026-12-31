<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use DateTime;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('entities')]
final class UnsupportedColumnType
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public DateTime $changedAt;
}
