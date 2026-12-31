<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use DateTimeImmutable;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\CreatedAt;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Attribute\UpdatedAt;
use SuperKernel\Orm\Tests\Fixture\Type\Money;
use SuperKernel\Orm\Tests\Fixture\Type\MoneyType;

#[Table('accounts')]
final class Account
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $owner;

    #[Column(type: MoneyType::class)]
    public ?Money $balance = null;

    #[Column('created_at')]
    #[CreatedAt]
    public ?DateTimeImmutable $createdAt = null;

    #[Column('updated_at')]
    #[UpdatedAt]
    public ?DateTimeImmutable $updatedAt = null;
}
