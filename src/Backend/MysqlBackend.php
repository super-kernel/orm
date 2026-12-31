<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Backend;

use DateTimeZone;
use SuperKernel\Attribute\Provider;
use SuperKernel\Mysql\Factory\MysqlFactory;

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

    public function select(?string $connection, string $sql, array $bindings = []): array
    {
        return $this->mysql->get($connection)->select($sql, $bindings);
    }

    public function scalar(?string $connection, string $sql, array $bindings = []): mixed
    {
        return $this->mysql->get($connection)->scalar($sql, $bindings);
    }

    public function execute(?string $connection, string $sql, array $bindings = []): int
    {
        return $this->mysql->get($connection)->execute($sql, $bindings);
    }

    public function lastInsertId(?string $connection): string
    {
        return $this->mysql->get($connection)->lastInsertId();
    }

    public function timeZone(?string $connection): DateTimeZone
    {
        return $this->mysql->get($connection)->timeZone();
    }
}
