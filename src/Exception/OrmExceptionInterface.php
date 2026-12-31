<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Exception;

use Throwable;

/** Marks the exceptions that the ORM raises itself; a failing statement raises its database's exception unchanged. */
interface OrmExceptionInterface extends Throwable
{
}
