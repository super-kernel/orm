<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Mapping;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;

final class NotAnEntity
{
    #[Id]
    #[Column]
    public ?int $id = null;
}
