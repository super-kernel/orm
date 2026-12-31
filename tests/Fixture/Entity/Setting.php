<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('settings')]
final class Setting
{
    #[Id(generated: false)]
    #[Column('setting_key')]
    public string $key;

    #[Column]
    public string $value;
}
