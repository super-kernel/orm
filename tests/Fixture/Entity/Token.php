<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

/** Marks an id as generated although its table fills it with a column default instead of AUTO_INCREMENT. */
#[Table('tokens')]
final class Token
{
    #[Id]
    #[Column]
    public ?string $id = null;

    #[Column]
    public string $label;
}
