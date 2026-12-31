<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use DateTimeZone;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\EntityMetadata;

use function array_key_exists;
use function sprintf;

/**
 * Finds the columns of an entity that differ from its snapshot.
 *
 * @internal
 */
final class Changes
{
    /**
     * A column that was read is written when its value differs, or every one after a rollback; a column that the row
     * lacked is written when its property changed from what it held then, or was initialized since. The id is never
     * written. The entity is an instance of the class that the metadata describes, so reading its properties cannot
     * fail.
     *
     * @param DateTimeZone $timeZone The zone in which the database receives dates
     *
     * @return array<string, mixed> The values to write, keyed by column
     *
     * @throws EntityMappingException When a property that was read is no longer initialized, or a value cannot be
     *                                written
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    public static function of(
        EntityMetadata $metadata,
        object         $entity,
        Snapshot       $snapshot,
        DateTimeZone   $timeZone,
    ): array
    {
        $changes = [];

        foreach ($metadata->columns as $column) {
            $name = $column->column;
            $read = array_key_exists($name, $snapshot->read);

            if ($column === $metadata->id) {
                continue;
            }

            if (!$column->property->isInitialized($entity)) {
                if ($read) {
                    throw new EntityMappingException(sprintf(
                        '%s::$%s must be initialized before its row is written.',
                        $metadata->class->getName(),
                        $column->property->getName(),
                    ));
                }

                continue;
            }

            $value = ColumnValues::toDatabase($column, $column->property->getValue($entity), $timeZone);
            $compared = SnapshotValue::of($value, $timeZone);
            // A read column changed when the snapshot is stale or the value differs; an unread one when it differs
            // from the default that the snapshot recorded, or when no default was recorded.
            $changed = $read
                ? $snapshot->stale || $compared !== $snapshot->read[$name]
                : !array_key_exists($name, $snapshot->defaults) || $compared !== $snapshot->defaults[$name];

            if ($changed) {
                $changes[$name] = $value;
            }
        }

        return $changes;
    }
}
