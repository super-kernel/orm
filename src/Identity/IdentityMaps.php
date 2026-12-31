<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use SuperKernel\Context\Context;
use WeakMap;

/**
 * Keeps the identity maps of the current coroutine, one for each configuration item, which end with the coroutine; a
 * child coroutine has its own.
 *
 * @internal
 */
final readonly class IdentityMaps
{
    public function __construct(private Snapshots $snapshots)
    {
    }

    /** @param string|null $connection The configuration item as the entity's Table names it; null for the default */
    public function of(?string $connection): IdentityMap
    {
        $all = Context::get(self::class);

        if (!$all instanceof WeakMap) {
            /** @var WeakMap<self, array<string, IdentityMap>> $all */
            $all = Context::set(self::class, new WeakMap());
        }

        $maps = $all[$this] ?? [];
        // A Table refuses an empty connection, so the empty key stands for the default item.
        $map = $maps[$connection ?? ''] ??= new IdentityMap($this->snapshots);
        $all->offsetSet($this, $maps);

        return $map;
    }

    /** @param string|null $connection The configuration item as entities' Table names it; null for every item */
    public function clear(?string $connection): void
    {
        $all = Context::get(self::class);

        if (!$all instanceof WeakMap) {
            return;
        }

        foreach ($all[$this] ?? [] as $key => $map) {
            if (null === $connection || $connection === (string) $key) {
                $map->clear();
            }
        }
    }
}
