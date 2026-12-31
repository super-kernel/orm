<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use RuntimeException;
use Throwable;

/**
 * Carries what a condition callback of an entity query threw through the query builder, so that it reaches the
 * caller unchanged instead of being taken for the builder's own error.
 *
 * @internal
 */
final class ConditionCallbackException extends RuntimeException implements OrmExceptionInterface
{
    public function __construct(public readonly Throwable $failure)
    {
        parent::__construct($failure->getMessage(), 0, $failure);
    }
}
