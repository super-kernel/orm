<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Contract;

use SuperKernel\Orm\ColumnContext;

/**
 * Converts the values of a column that #[Column(type: ...)] names, for a property type that the built-in conversions
 * do not cover. The container creates one instance of the class, so it may receive services through its constructor.
 *
 * Null never reaches the type: a null column reads as null into a nullable property, a null property writes NULL, and
 * a null criterion compares with IS NULL. Exceptions that the type throws pass unchanged.
 */
interface ColumnTypeInterface
{
    /**
     * @param mixed $value The column's value as the database returns it, never null
     *
     * @return mixed The value that the property takes
     */
    public function toProperty(mixed $value, ColumnContext $context): mixed;

    /**
     * @param mixed $value The property's value, never null
     *
     * @return mixed The value to write: a scalar, a DateTimeInterface, a BackedEnum case, or null
     */
    public function toDatabase(mixed $value, ColumnContext $context): mixed;

    /**
     * Convert a criterion that a query compares with the column, so that the database never converts it first.
     *
     * @param mixed $value The criterion as the query received it, never null
     *
     * @return mixed The value to compare: a scalar, a DateTimeInterface, or a BackedEnum case
     */
    public function toCriterion(mixed $value, ColumnContext $context): mixed;
}
