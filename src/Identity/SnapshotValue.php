<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Turns a value to write into one that compares with ===, as a date compares by the text that the database receives.
 *
 * @internal
 */
final class SnapshotValue
{
    /** @param DateTimeZone $timeZone The zone in which the database receives dates */
    public static function of(mixed $value, DateTimeZone $timeZone): mixed
    {
        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)->setTimezone($timeZone)->format('Y-m-d H:i:s.u')
            : $value;
    }
}
