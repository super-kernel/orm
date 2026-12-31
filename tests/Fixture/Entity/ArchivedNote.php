<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Entity;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('archived_notes', connection: 'archive')]
final class ArchivedNote
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $text;
}
