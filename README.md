<p align="right">
  <strong>English</strong> | <a href="README.zh-CN.md">中文文档</a>
</p>

# SuperKernel ORM

`super-kernel/orm` maps classes to database tables with attributes and reads and writes them as entities, on the pooled MySQL connections of [`super-kernel/mysql`](https://github.com/super-kernel/mysql).

## Installation

```bash
composer require super-kernel/orm
```

The package runs on [`super-kernel/mysql`](https://github.com/super-kernel/mysql): it uses its configuration items, pool, and transactions, and so needs its `pdo_mysql` and Swoole `>=6.2.3 <6.3` extensions and a MySQL 8.0.19 or later server. MySQL is the only database it supports. It needs SKERNEL to build the project.

## What it provides

- `EntityManager`, which finds, counts, saves, and deletes objects mapped by the `Table`, `Column`, and `Id` attributes, and turns the rows of any SQL into such objects.
- Entities of any configuration item, chosen with `Table(connection:)`, on the coroutine's database of that item and so in its transaction.
- Typed properties as columns: `int`, `float`, `string`, `bool`, `array` for JSON, `DateTimeImmutable` in the item's time zone, and backed enums.
- Criteria checked against their columns, so that MySQL never converts a value before comparing it.
- Ids that MySQL generates with AUTO_INCREMENT, or that the application assigns.
- Mapping errors raised as one exception when a class is first used.

It does not provide:

- databases other than MySQL, or schema migrations, which [`super-kernel/mysql-migration`](https://github.com/super-kernel/mysql-migration) provides;
- relations, lazy loading, composite keys, or inheritance between entities;
- an identity map or change tracking: each read returns new objects, and an update writes every column;
- an Active Record base class or a static proxy.

## Quick start

In an application created from `super-kernel/skeleton` with `super-kernel/orm` installed and MySQL serving the database `app` to the user `app` on `127.0.0.1:3306`, declare the connection. Save it as `src/Config/MysqlConfigurations.php`:

```php
<?php

declare(strict_types=1);

namespace Src\Config;

use SuperKernel\Attribute\Configuration;
use SuperKernel\Contract\MultipleConfigInterface;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Factory\MysqlConnectionFactory;
use SuperKernel\Pool\Capacity\CoroutineCapacity;
use SuperKernel\Pool\Config\PoolOption;

#[Configuration(MysqlConfig::class)]
final class MysqlConfigurations implements MultipleConfigInterface
{
    #[Configuration]
    public function primary(): MysqlConfig
    {
        return new MysqlConfig(
            poolOption: new PoolOption(
                factory: new MysqlConnectionFactory(),
                capacity: new CoroutineCapacity(8),
            ),
            host: '127.0.0.1',
            port: 3306,
            database: 'app',
            username: 'app',
            password: 'secret',
        );
    }
}
```

Map a table to a class. Save it as `src/Entity/Note.php`:

```php
<?php

declare(strict_types=1);

namespace Src\Entity;

use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;

#[Table('notes')]
final class Note
{
    #[Id]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $text;
}
```

Use both inside a coroutine. Save the script as `bin/notes.php`:

```php
<?php

declare(strict_types=1);

use Src\Entity\Note;
use SuperKernel\Context\ApplicationContext;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Orm\EntityManager;

use function Swoole\Coroutine\run;

require dirname(__DIR__) . '/vendor/autoload.php';

run(static function (): void {
    $container = ApplicationContext::getContainer();
    $database = $container->get(MysqlFactory::class)->get();
    $database->execute('CREATE TABLE IF NOT EXISTS notes (id INT AUTO_INCREMENT PRIMARY KEY, text VARCHAR(200) NOT NULL)');

    $note = new Note();
    $note->text = 'Hello from MySQL';
    $container->get(EntityManager::class)->save($note);

    echo $database->scalar('SELECT text FROM notes WHERE id = ?', [$note->id]), PHP_EOL;

    $container->get(MysqlPool::class)->close();
});
```

Build the project and run the script:

```bash
skernel build
php bin/notes.php
```

It prints `Hello from MySQL`.

## Public surface

| Name | Kind | Purpose |
| --- | --- | --- |
| `SuperKernel\Orm\EntityManager` | Class | `find()`, `findOneBy()`, `findBy()`, `count()`, `query()`, `save()`, `insert()`, `update()`, and `delete()` for entities. |
| `SuperKernel\Orm\Attribute\Table` | Attribute | Maps an entity class to a table, and with `connection:` to a named item. |
| `SuperKernel\Orm\Attribute\Column` | Attribute | Maps a property to a column, named after the property unless a name is given. |
| `SuperKernel\Orm\Attribute\Id` | Attribute | Marks the id column; `generated: false` declares an id that MySQL does not generate. |
| `SuperKernel\Orm\Exception\EntityMappingException` | Exception | Reports an invalid mapping, or a value that its column cannot hold. |
| `SuperKernel\Orm\Exception\OrmExceptionInterface` | Interface | Implemented by every exception that the package raises itself. |

## Behavior to know

- `save()` inserts an entity whose generated id is null or not initialized, which then receives its AUTO_INCREMENT value, and updates any other; an id that MySQL does not generate needs `#[Id(generated: false)]`, `insert()`, and `update()`. Entity operations use the coroutine's database of their item and so share its transaction. A criterion must suit its column, such as an int for an integer column, or it raises `InvalidArgumentException`, and an entity that `query()` read without all its columns cannot be updated. A JSON column maps to an array, so an empty JSON object reads as a list. An invalid mapping raises `SuperKernel\Orm\Exception\EntityMappingException` when the class is first used.
- A failing statement raises the exception of [`super-kernel/mysql`](https://github.com/super-kernel/mysql) unchanged: `SuperKernel\Mysql\Exception\MysqlQueryException` with its `sqlState` and `driverCode`, so a retry on a deadlock catches the same type as with SQL. The exceptions that the package raises itself implement `OrmExceptionInterface`.
- Entity operations run only inside a coroutine; elsewhere they raise the `SuperKernel\Pool\Exception\PoolException` with which [`super-kernel/mysql`](https://github.com/super-kernel/mysql) refuses to lend a database.
- A mapping is read from the class when it is first used, so entity classes need no build. `EntityManager` is found in the build metadata: run `skernel build` again after installing the package, or start with `skernel run`, which builds first.

## Documentation

The developer documentation covers entity mapping, criteria and conversions, transactions, the error messages, and what not to do: [SuperKernel ORM](https://github.com/super-kernel/.github/blob/main/docs/en/components/orm.md).

## License

Released under the MIT License. See [LICENSE](LICENSE).
