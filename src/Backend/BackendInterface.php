<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Backend;

use DateTimeZone;
use SuperKernel\Mysql\Query\QueryBuilder;
use Throwable;

/**
 * Builds and runs the entity manager's statements on the database of a configuration item in the current coroutine.
 *
 * @internal MySQL is the only backend, so this seam stays private until a second backend makes it public
 */
interface BackendInterface
{
    /**
     * @return QueryBuilder A query of the table on the coroutine's database of the item
     *
     * @throws Throwable When acquiring the database fails
     */
    public function table(?string $connection, string $table): QueryBuilder;

    /**
     * @param array<array-key, mixed> $bindings
     *
     * @return list<array<string, mixed>> The rows, keyed by column name
     *
     * @throws Throwable When acquiring the database or running the query fails
     */
    public function select(?string $connection, string $sql, array $bindings = []): array;

    /**
     * @return DateTimeZone The zone in which the database exchanges dates
     *
     * @throws Throwable When acquiring the database fails
     */
    public function timeZone(?string $connection): DateTimeZone;

    /**
     * Run the callback when the transaction level that is active now is rolled back; outside a transaction, never.
     *
     * @param callable(): void $callback
     *
     * @throws Throwable When acquiring the database fails
     */
    public function afterRollBack(?string $connection, callable $callback): void;

    /**
     * Run the callback after the outermost commit of the transaction that is active now, never when its level is
     * rolled back, and at once outside a transaction.
     *
     * @param callable(): void $callback
     *
     * @throws Throwable When acquiring the database fails, or the callback fails outside a transaction, after the
     *                   statements before it committed
     */
    public function afterCommit(?string $connection, callable $callback): void;

    /**
     * Run the callback in a transaction of the coroutine's database of the item, or in a savepoint when one is active
     * there: commit when it returns, roll back when it throws, and let its failure pass unchanged.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T The callback's result
     *
     * @throws Throwable When acquiring the database, the callback, beginning the transaction, or the commit fails
     */
    public function transaction(?string $connection, callable $callback): mixed;
}
