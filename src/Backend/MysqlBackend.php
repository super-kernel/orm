<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Backend;

use DateTimeZone;
use SuperKernel\Attribute\Provider;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Query\QueryBuilder;

/**
 * Runs the entity manager's statements through the current coroutine's Database of super-kernel/mysql, so that they
 * take part in its transaction, and lets its failures pass unchanged.
 *
 * @internal
 */
#[Provider(BackendInterface::class)]
final readonly class MysqlBackend implements BackendInterface
{
    public function __construct(private MysqlFactory $mysql)
    {
    }

    public function table(?string $connection, string $table): QueryBuilder
    {
        return $this->mysql->get($connection)->table($table);
    }

    public function select(?string $connection, string $sql, array $bindings = []): array
    {
        return $this->mysql->get($connection)->select($sql, $bindings);
    }

    public function timeZone(?string $connection): DateTimeZone
    {
        return $this->mysql->get($connection)->timeZone();
    }

    public function afterRollBack(?string $connection, callable $callback): void
    {
        $this->mysql->get($connection)->afterRollBack($callback);
    }

    public function afterCommit(?string $connection, callable $callback): void
    {
        $this->mysql->get($connection)->afterCommit($callback);
    }

    public function transaction(?string $connection, callable $callback): mixed
    {
        return $this->mysql->get($connection)->transaction(static fn(): mixed => $callback());
    }
}
