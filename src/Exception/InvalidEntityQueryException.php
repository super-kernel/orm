<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use LogicException;

/** Reports an entity query that cannot be written as it was built, such as an offset without a limit. */
final class InvalidEntityQueryException extends LogicException implements OrmExceptionInterface
{
}
