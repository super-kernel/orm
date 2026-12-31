<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Persistence;

use DateTimeImmutable;
use DateTimeZone;

use function time;

/**
 * Gives the value of a CreatedAt or UpdatedAt column: the current second, which every DATETIME and TIMESTAMP column
 * stores without rounding.
 *
 * @internal
 */
final class Timestamp
{
    /** @param DateTimeZone $timeZone The zone of the entity's database */
    public static function now(DateTimeZone $timeZone): DateTimeImmutable
    {
        return DateTimeImmutable::createFromTimestamp(time())->setTimezone($timeZone);
    }
}
