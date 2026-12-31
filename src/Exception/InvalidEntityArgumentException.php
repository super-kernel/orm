<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use InvalidArgumentException;

/**
 * Reports an argument that the ORM refuses: a mapping attribute's argument, a criterion that does not suit its
 * column, an order, a limit, an offset, a page, or a condition that an entity query cannot write.
 */
final class InvalidEntityArgumentException extends InvalidArgumentException implements OrmExceptionInterface
{
}
