<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Backend;

use Closure;
use InvalidArgumentException;
use LogicException;
use SuperKernel\Orm\Exception\ConditionCallbackException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use Throwable;

/**
 * Raises the query builder's argument and query errors as the ORM's own, with the same message and the builder's
 * exception as the previous one, so that an entity query names no backend type in its errors. It takes only the calls
 * that build a query, which run no statement, so that what the database raises never passes through it.
 *
 * @internal
 */
final class QueryErrors
{
    /**
     * Run a call on the query builder that builds a query and runs no statement, so that each SPL argument or logic
     * error that it raises is the query's own.
     *
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     *
     * @throws InvalidEntityArgumentException When the builder refuses an argument
     * @throws InvalidEntityQueryException    When the builder cannot write the query
     */
    public static function translate(Closure $call): mixed
    {
        try {
            return $call();
        } catch (InvalidArgumentException $exception) {
            throw new InvalidEntityArgumentException($exception->getMessage(), 0, $exception);
        } catch (LogicException $exception) {
            throw new InvalidEntityQueryException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Run a call on the query builder that invokes a condition callback, which reports what it threw as a
     * ConditionCallbackException: that passes to the caller unchanged, and the builder's own errors are translated.
     *
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     *
     * @throws InvalidEntityArgumentException When the builder refuses an argument
     * @throws InvalidEntityQueryException    When the builder cannot write the query
     * @throws Throwable                      When the condition callback throws
     */
    public static function group(Closure $call): mixed
    {
        try {
            return self::translate($call);
        } catch (ConditionCallbackException $exception) {
            throw $exception->failure;
        }
    }
}
