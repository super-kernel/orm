<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Attribute;

use Attribute;

/**
 * Marks the date column set to the current second, in the zone of the entity's database: by insert() when the property
 * is null or not initialized, and by every update that writes another column unless the update changes it too.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class UpdatedAt
{
}
