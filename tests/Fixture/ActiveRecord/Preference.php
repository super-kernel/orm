<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\ActiveRecord;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Model;

#[Table('settings')]
final class Preference extends Model
{
    #[Id(generated: false)]
    #[Column('setting_key')]
    public string $key;

    #[Column]
    public string $value;
}
