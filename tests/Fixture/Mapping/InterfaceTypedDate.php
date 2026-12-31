<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use DateTimeInterface;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('entities')]
final class InterfaceTypedDate
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column('happened_at')]
    public DateTimeInterface $happenedAt;
}
