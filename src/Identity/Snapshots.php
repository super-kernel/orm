<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use DateTimeZone;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Mapping\ColumnMetadata;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\EntityMetadata;
use WeakMap;

use function array_all;
use function array_diff_key;
use function array_key_exists;

/**
 * Keeps the snapshot of every entity that was read or written, for as long as the entity lives.
 *
 * @internal
 */
final readonly class Snapshots
{
    /** @var WeakMap<object, Snapshot> */
    private WeakMap $snapshots;

    public function __construct()
    {
        $this->snapshots = new WeakMap();
    }

    /**
     * Record what the database holds for the entity: the columns of the row it was read from, or, without a row, every
     * initialized column after a write.
     *
     * @param array<string, mixed>|null $row      The row the entity was read from
     * @param DateTimeZone              $timeZone The zone in which the database receives dates
     *
     * @throws EntityMappingException When a value cannot be written
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    public function take(EntityMetadata $metadata, object $entity, DateTimeZone $timeZone, ?array $row = null): void
    {
        $read = [];
        $defaults = [];

        foreach ($metadata->columns as $column) {
            if (!$column->property->isInitialized($entity)) {
                continue;
            }

            $value = SnapshotValue::of(
                ColumnValues::toDatabase($column, $column->property->getValue($entity), $timeZone),
                $timeZone,
            );

            if (null === $row || array_key_exists($column->column, $row)) {
                $read[$column->column] = $value;
            } else {
                $defaults[$column->column] = $value;
            }
        }

        $this->snapshots->offsetSet($entity, new Snapshot($read, $defaults));
    }

    /**
     * Record that the database now holds the written values.
     *
     * @param array<string, mixed> $values   The values written, keyed by column
     * @param DateTimeZone         $timeZone The zone in which the database receives dates
     */
    public function written(object $entity, array $values, DateTimeZone $timeZone): void
    {
        $snapshot = $this->snapshots[$entity] ?? new Snapshot([]);
        $read = $snapshot->stale ? [] : $snapshot->read;

        foreach ($values as $column => $value) {
            $read[$column] = SnapshotValue::of($value, $timeZone);
        }

        $this->snapshots->offsetSet($entity, new Snapshot($read, array_diff_key($snapshot->defaults, $values)));
    }

    /**
     * Whether the entity's snapshot holds every column as read or written, so that the entity holds its whole row and
     * may be the one of that row.
     */
    public function covers(EntityMetadata $metadata, object $entity): bool
    {
        $read = $this->snapshots[$entity]->read ?? [];

        return array_all(
            $metadata->columns,
            static fn(ColumnMetadata $column): bool => array_key_exists($column->column, $read),
        );
    }

    public function get(object $entity): ?Snapshot
    {
        return $this->snapshots[$entity] ?? null;
    }

    /** Mark what the snapshot read as undone, so that the next update writes it again. */
    public function stale(object $entity): void
    {
        $snapshot = $this->snapshots[$entity] ?? null;

        if (null !== $snapshot) {
            $this->snapshots->offsetSet($entity, new Snapshot($snapshot->read, $snapshot->defaults, true));
        }
    }

    public function forget(object $entity): void
    {
        $this->snapshots->offsetUnset($entity);
    }
}
