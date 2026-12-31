<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Attribute;

use Attribute;

/**
 * Marks the date column that insert() sets to the current second, in the zone of the entity's database, when the
 * property is null or not initialized.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class CreatedAt
{
}
