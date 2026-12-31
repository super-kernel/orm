<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture;

use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Factory\MysqlConnectionFactory;
use SuperKernel\Pool\Capacity\CoroutineCapacity;
use SuperKernel\Pool\Config\PoolOption;
use SuperKernel\Pool\Constants\HealthCheckMode;

final class MysqlOptions
{
    public static function create(
        string  $host = '127.0.0.1',
        int     $port = 3306,
        ?string $database = 'superkernel_test',
        string  $username = 'root',
        ?string $password = null,
        ?string $timezone = null,
    ): MysqlConfig
    {
        return new MysqlConfig(
            poolOption: new PoolOption(
                factory: new MysqlConnectionFactory(),
                capacity: new CoroutineCapacity(2),
                waitTimeout: 0.5,
                healthChecks: HealthCheckMode::OnBorrowAndReturn,
            ),
            host: $host,
            port: $port,
            database: $database,
            username: $username,
            password: $password,
            timezone: $timezone,
        );
    }
}
