<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use RuntimeException;

/** Reports that no row matches an entity that findOrFail(), firstOrFail(), or refresh() requires. */
final class EntityNotFoundException extends RuntimeException implements OrmExceptionInterface
{
}
