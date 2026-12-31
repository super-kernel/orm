<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use RuntimeException;

/** Reports an entity class whose mapping is invalid, or an entity value that its column cannot hold. */
final class EntityMappingException extends RuntimeException implements OrmExceptionInterface
{
}
