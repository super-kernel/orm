<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

enum MemberStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}
