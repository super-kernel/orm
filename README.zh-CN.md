<p align="right">
  <a href="README.md">English</a> | <strong>中文文档</strong>
</p>

# SuperKernel ORM

`super-kernel/orm` 用注解把类映射到数据库表，并把它们作为实体读写，使用 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 的池化 MySQL 连接。

## 安装

```bash
composer require super-kernel/orm
```

本包运行在 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 之上：它使用其配置条目、连接池和事务，因此需要该包所需的 `pdo_mysql` 扩展、`>=6.2.3 <6.3` 的 Swoole 扩展以及 MySQL 8.0.19 或更高版本的服务器。MySQL 是它唯一支持的数据库。它需要 SKERNEL 构建项目。

## 提供的能力

- `EntityManager`：查找、计数、保存和删除由 `Table`、`Column` 和 `Id` 注解映射的对象，并把任意 SQL 的结果行转换为这类对象。
- 任意配置条目的实体，用 `Table(connection:)` 选择条目，使用协程中该条目的数据库，因此处于它的事务中。
- 作为列的类型化属性：`int`、`float`、`string`、`bool`、对应 JSON 的 `array`、按条目时区处理的 `DateTimeImmutable`，以及回退枚举。
- 按列校验的条件值，使 MySQL 在比较之前从不转换值。
- 由 MySQL 通过 AUTO_INCREMENT 生成或由应用指定的主键。
- 在首次使用类时以同一种异常抛出的映射错误。

它不提供：

- MySQL 以外的数据库，或数据库结构迁移（由 [`super-kernel/mysql-migration`](https://github.com/super-kernel/mysql-migration) 提供）；
- 实体之间的关联、延迟加载、复合主键或继承；
- 标识映射或变更跟踪：每次读取都返回新对象，更新会写入每一列；
- Active Record 基类或静态代理。

## 快速开始

在由 `super-kernel/skeleton` 创建、安装了 `super-kernel/orm`、并且 MySQL 在 `127.0.0.1:3306` 上为用户 `app` 提供数据库 `app` 的应用中，声明连接。将它保存为 `src/Config/MysqlConfigurations.php`：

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

把一张数据表映射到一个类。将它保存为 `src/Entity/Note.php`：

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

在协程中同时使用两者。将脚本保存为 `bin/notes.php`：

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

构建项目并运行脚本：

```bash
skernel build
php bin/notes.php
```

它会打印 `Hello from MySQL`。

## 公开接口

| 名称 | 类别 | 用途 |
| --- | --- | --- |
| `SuperKernel\Orm\EntityManager` | 类 | 为实体提供 `find()`、`findOneBy()`、`findBy()`、`count()`、`query()`、`save()`、`insert()`、`update()` 和 `delete()`。 |
| `SuperKernel\Orm\Attribute\Table` | 注解 | 把实体类映射到数据表，并可用 `connection:` 映射到命名条目。 |
| `SuperKernel\Orm\Attribute\Column` | 注解 | 把属性映射到列；未给出名称时，列名与属性名相同。 |
| `SuperKernel\Orm\Attribute\Id` | 注解 | 标记主键列；`generated: false` 声明一个不由 MySQL 生成的主键。 |
| `SuperKernel\Orm\Exception\EntityMappingException` | 异常 | 报告无效的映射，或列无法容纳的值。 |
| `SuperKernel\Orm\Exception\OrmExceptionInterface` | 接口 | 由本包自身抛出的每个异常实现。 |

## 需要了解的行为

- `save()` 会插入生成型主键为 null 或未初始化的实体，随后该实体获得其 AUTO_INCREMENT 值，其他实体则会被更新；不由 MySQL 生成的主键需要 `#[Id(generated: false)]`、`insert()` 和 `update()`。实体操作使用协程中其条目的数据库，因此与它共享事务。条件值必须与它的列相符，例如整数列要用 int，否则抛出 `InvalidArgumentException`；`query()` 读出时缺少部分列的实体不能被更新。JSON 列映射为数组，因此空的 JSON 对象会读成列表。无效的映射会在首次使用该类时抛出 `SuperKernel\Orm\Exception\EntityMappingException`。
- 失败的语句会原样抛出 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 的异常：带有 `sqlState` 和 `driverCode` 的 `SuperKernel\Mysql\Exception\MysqlQueryException`，因此针对死锁的重试捕获的类型与使用 SQL 时相同。本包自身抛出的异常实现 `OrmExceptionInterface`。
- 实体操作只能在协程中运行；在其他地方，它们会抛出 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 拒绝借出数据库时使用的 `SuperKernel\Pool\Exception\PoolException`。
- 映射在类首次使用时从类中读取，因此实体类无需构建。`EntityManager` 通过构建元数据被发现：安装本包后请再次运行 `skernel build`，或使用会先进行构建的 `skernel run` 启动。

## 文档

开发者文档介绍了实体映射、条件与转换、事务、错误消息以及不要这样做的事项：[SuperKernel ORM](https://github.com/super-kernel/.github/blob/main/docs/zh-CN/components/orm.md)。

## 许可证

基于 MIT 许可证发布，详见 [LICENSE](LICENSE)。
