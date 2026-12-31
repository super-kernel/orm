<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Type;

final readonly class Money
{
    public function __construct(public int $cents)
    {
    }
}
