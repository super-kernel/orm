<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

enum MemberLevel: int
{
    case Basic = 1;
    case Premium = 2;
}
