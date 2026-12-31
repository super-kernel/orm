<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

/**
 * The column values of an entity as the database last held them, to find the columns that a save must write.
 *
 * @internal
 */
final readonly class Snapshot
{
    /**
     * @param array<string, mixed> $read     The values of the columns that were read or written, keyed by column, as
     *                                       SnapshotValue compares them
     * @param array<string, mixed> $defaults The values that the other initialized properties held then, which the
     *                                       database may not hold
     * @param bool                 $stale    Whether a rollback undid what the read values describe, so that every
     *                                       one of them is written again
     */
    public function __construct(public array $read, public array $defaults = [], public bool $stale = false)
    {
    }
}
