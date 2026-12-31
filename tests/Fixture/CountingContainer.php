<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture;

use Psr\Container\ContainerInterface;

/** Serves fixed entries and counts how often each was asked for. */
final class CountingContainer implements ContainerInterface
{
    /** @var array<string, int> */
    public array $gets = [];

    /** @param array<string, object> $entries Entries keyed by id */
    public function __construct(private readonly array $entries)
    {
    }

    public function get(string $id): object
    {
        $this->gets[$id] = ($this->gets[$id] ?? 0) + 1;

        return $this->entries[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}
