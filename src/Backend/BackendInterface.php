<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Backend;

use DateTimeZone;
use Throwable;

/**
 * Runs the entity manager's statements on the database of a configuration item in the current coroutine.
 *
 * @internal MySQL is the only backend, so this seam stays private until a second backend makes it public
 */
interface BackendInterface
{
    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return list<array<string, mixed>> The rows, keyed by column name
     *
     * @throws Throwable When acquiring the database or running the query fails
     */
    public function select(?string $connection, string $sql, array $bindings = []): array;

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return mixed The first column of the first row, or null without a row
     *
     * @throws Throwable When acquiring the database or running the query fails
     */
    public function scalar(?string $connection, string $sql, array $bindings = []): mixed;

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return int The number of rows that the statement changed
     *
     * @throws Throwable When acquiring the database or running the statement fails
     */
    public function execute(?string $connection, string $sql, array $bindings = []): int;

    /**
     * @return string The value that the last insert generated, or "0" when it generated none
     *
     * @throws Throwable When acquiring the database fails
     */
    public function lastInsertId(?string $connection): string;

    /**
     * @return DateTimeZone The zone in which the database exchanges dates
     *
     * @throws Throwable When acquiring the database fails
     */
    public function timeZone(?string $connection): DateTimeZone;
}
