<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use DateTimeZone;
use ReflectionProperty;

/** Describes the column whose value a ColumnTypeInterface converts. */
final readonly class ColumnContext
{
    /**
     * @param ReflectionProperty $property The entity property that the column maps to
     * @param string             $column   The column's name
     * @param DateTimeZone       $timeZone The zone in which the entity's database exchanges dates
     */
    public function __construct(
        public ReflectionProperty $property,
        public string             $column,
        public DateTimeZone       $timeZone,
    )
    {
    }
}
