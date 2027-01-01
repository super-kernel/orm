<p align="right">
  <a href="README.md">English</a> | <strong>中文文档</strong>
</p>

# SuperKernel ORM

`super-kernel/orm` 用注解把类映射到数据库表，并把它们作为实体读写，使用 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 的池化 MySQL 连接。

## 安装

```bash
composer require super-kernel/orm
```

本包运行在 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 之上：它使用其配置条目、连接池和事务，因此需要该包所需的 `pdo_mysql` 扩展、`>=6.2.3 <6.3` 的 Swoole 扩展以及 MySQL 8.0.19 或更高版本的服务器。MySQL 是它唯一支持的数据库。它需要 SKERNEL 构建项目。它的实体事件需要应用容器中有一个 PSR-14 事件分发器，例如 [`super-kernel/event-dispatcher`](https://github.com/super-kernel/event-dispatcher)。

## 提供的能力

- `EntityManager`：查找、计数、保存、删除、刷新和分离由 `Table`、`Column` 和 `Id` 注解映射的对象，并把任意 SQL 的结果行转换为这类对象；每个协程中每一行只对应一个对象，更新只写入发生变化的列；实体可属于 `Table(connection:)` 选择的任意配置条目，使用协程中该条目的数据库，因此处于它的事务中。
- `Model`：Active Record 基类。继承它的实体可以读写自身，如 `User::find(1)` 和 `$user->save()`，并通过同一个 `EntityManager` 完成，因此两种方式共享实体、变更跟踪、关联和事务。
- 按属性名筛选、排序、加锁和分页的实体查询与仓储，条件值按列校验，使 MySQL 在比较之前从不转换值。
- 作为列的类型化属性：`int`、`float`、`string`、`bool`、对应 JSON 的 `array`、按条目时区处理的 `DateTimeImmutable`、回退枚举，以及通过你自己的列类型类支持的任何其他类型；`CreatedAt` 和 `UpdatedAt` 时间戳；以及由 MySQL 通过 AUTO_INCREMENT 生成或由应用指定的主键。
- `BelongsTo`、`HasOne` 和 `HasMany` 关联，由 `with()` 或 `load()` 预先加载，每个关联一条语句，包括嵌套路径和约束，因此任何属性访问都不会执行语句。
- 应用拥有事件分发器时，每次插入、更新和删除前后的 PSR-14 事件：语句之前的 `EntityInserting`、`EntityUpdating` 和 `EntityDeleting`，监听器可以否决它们；写入提交之后的 `EntityInserted`、`EntityUpdated` 和 `EntityDeleted`，回滚之后从不分发。

它不提供：

- MySQL 以外的数据库，或数据库结构迁移（由 [`super-kernel/mysql-migration`](https://github.com/super-kernel/mysql-migration) 提供）；
- 延迟加载、多对多关联、随所属实体一起保存关联实体、复合主键或实体之间的继承；
- 通过实体查询更新或删除多行，或推迟写入的工作单元：每次写入都立即执行；
- 实体方法中的钩子或在类上注册的观察者：实体事件交给 PSR-14 监听器，例如 [`super-kernel/event-dispatcher`](https://github.com/super-kernel/event-dispatcher) 通过 `#[Listener]` 找到的监听器。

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
skernel php bin/notes.php
```

它会打印 `Hello from MySQL`。

## 公开接口

| 名称 | 类别 | 用途 |
| --- | --- | --- |
| `SuperKernel\Orm\EntityManager` | 类 | 为实体提供 `find()`、`findOrFail()`、`findOneBy()`、`findBy()`、`count()`、`query()`、`from()`、`repository()`、`save()`、`insert()`、`update()`、`delete()`、`refresh()`、`isDirty()`、`detach()`、`clear()` 和 `transaction()`，为其关联提供 `load()` 和 `isLoaded()`，并为其事件提供 `withoutEvents()`。 |
| `SuperKernel\Orm\Model` | 类 | 能读写自身的实体的基类：静态方法 `find()`、`findOrFail()`、`findOneBy()`、`findBy()`、`count()`、返回实体查询的 `query()` 和 `transaction()`，以及实体上的 `save()`、`insert()`、`update()`、`delete()`、`refresh()`、`detach()`、`isDirty()`、`load()` 和 `isLoaded()`。 |
| `SuperKernel\Orm\EntityQuery` | 类 | 由 `from()` 开始的单个实体类的不可变查询：按属性名的 `where()` 及其变体、`orderBy()`、`limit()`、`offset()`、加锁、用于关联的 `with()`、`get()`、`first()`、`firstOrFail()`、`count()`、`exists()` 和 `paginate()`。 |
| `SuperKernel\Orm\Repository` | 类 | 由 `repository()` 得到的单个实体类的读取操作：`find()`、`findOrFail()`、`findOneBy()`、`findBy()`、`count()` 和 `query()`。 |
| `SuperKernel\Orm\Page` | 类 | `paginate()` 返回的一页：`items`、`total`、`perPage`、`page` 和 `lastPage()`。 |
| `SuperKernel\Orm\Attribute\Table` | 注解 | 把实体类映射到数据表或 `schema.table`，并可用 `connection:` 映射到命名条目。 |
| `SuperKernel\Orm\Attribute\Column` | 注解 | 把属性映射到列；未给出名称时，列名与属性名相同；用 `type:` 指定转换其值的列类型类。 |
| `SuperKernel\Orm\Attribute\Id` | 注解 | 标记主键列；`generated: false` 声明一个不由 MySQL 生成的主键。 |
| `SuperKernel\Orm\Attribute\BelongsTo` | 注解 | 把实体关联到其外键属性所指的那一个实体，例如书关联到它的作者；`ownerKey:` 指定关联实体中主键以外的属性。 |
| `SuperKernel\Orm\Attribute\HasOne` | 注解 | 把实体关联到外键属性指向它的那一个实体，例如作者关联到其简介；`ownerKey:` 指定本实体中主键以外的属性。 |
| `SuperKernel\Orm\Attribute\HasMany` | 注解 | 把实体关联到外键属性指向它的实体列表，例如作者关联到其书籍；`ownerKey:` 与 `HasOne` 相同。 |
| `SuperKernel\Orm\Attribute\CreatedAt` | 注解 | 标记日期列，`insert()` 在它没有日期时设置它。 |
| `SuperKernel\Orm\Attribute\UpdatedAt` | 注解 | 标记日期列，`insert()` 在它没有日期时设置它，每次写入其他列的更新也会设置它。 |
| `SuperKernel\Orm\Contract\ColumnTypeInterface` | 接口 | 用 `toProperty()`、`toDatabase()` 和 `toCriterion()` 转换列的值，每个方法都会得到带有 `property`、`column` 和 `timeZone` 的 `SuperKernel\Orm\ColumnContext`。 |
| `SuperKernel\Orm\Event\EntityInserting` | 事件 | 在插入检查并写入实体之前分发；监听器仍可设置属性，或用 `veto()` 否决插入。 |
| `SuperKernel\Orm\Event\EntityInserted` | 事件 | 插入的行提交后分发；实体已持有其主键。 |
| `SuperKernel\Orm\Event\EntityUpdating` | 事件 | 在更新语句之前分发，带有更新找到的待写入属性 `changedProperties`；监听器可以修改更多属性，它们也会被写入，或用 `veto()` 否决更新。 |
| `SuperKernel\Orm\Event\EntityUpdated` | 事件 | 更新的行提交后分发，带有更新写入的属性 `changedProperties`。 |
| `SuperKernel\Orm\Event\EntityDeleting` | 事件 | 在删除语句之前分发；监听器可以用 `veto()` 否决删除。 |
| `SuperKernel\Orm\Event\EntityDeleted` | 事件 | 删除的行提交后分发。 |
| `SuperKernel\Orm\Event\EntityEvent` | 事件 | 六个事件的基类，持有 `entity`；它的监听器会收到全部六个事件。 |
| `SuperKernel\Orm\Event\VetoableEntityEvent` | 事件 | 三个语句前事件的基类：`veto(string $reason)`、`vetoReason()` 以及 PSR-14 的 `isPropagationStopped()`。 |
| `SuperKernel\Orm\Exception\OperationVetoedException` | 异常 | 报告在语句之前被监听器否决的插入、更新或删除，带有被否决的 `event`；它继承 PHP 的 `RuntimeException`。 |
| `SuperKernel\Orm\Exception\EntityNotFoundException` | 异常 | 报告 `findOrFail()`、`firstOrFail()` 或 `refresh()` 没有找到行。 |
| `SuperKernel\Orm\Exception\EntityMappingException` | 异常 | 报告无效的映射，或列无法容纳的值。 |
| `SuperKernel\Orm\Exception\InvalidEntityArgumentException` | 异常 | 报告被拒绝的参数，例如与列不相符的条件值；它继承 PHP 的 `InvalidArgumentException`。 |
| `SuperKernel\Orm\Exception\InvalidEntityQueryException` | 异常 | 报告无法写出的实体查询，例如没有 limit 的 offset；它继承 PHP 的 `LogicException`。 |
| `SuperKernel\Orm\Exception\OrmExceptionInterface` | 接口 | 由本包自身抛出的每个异常实现。 |

## 需要了解的行为

- 在一个协程中，每个条目为每一行只保留一个对象：对已读取或写入过的行调用 `find()` 不执行任何语句，每次读取都按原样返回该对象，保留未保存的修改，并忽略此后 SQL 所做的修改；`refresh()` 会重新读取该行，行已不存在时抛出 `EntityNotFoundException`，消息为 `The Src\Entity\Note to refresh no longer has its row.`。`detach()` 忘记一个实体，`clear()` 忘记协程中的所有实体，`clear('archive')` 忘记某个条目的实体，长时间运行的协程可以借此释放内存。其他每个协程（包括子协程）都有自己的对象。若协程在某个事务中读取或写入过该条目的实体，则该事务的回滚（包括回滚到保存点）会忘记该条目的所有实体，它们的下一次更新会重新写入读取过的每一列；若协程在其中既未读取也未写入，回滚会保留这些实体。
- `update()` 和 `save()` 只写入自实体上次读取或写入以来发生变化的列，没有变化时不执行任何语句，因此期间被 SQL 修改的列会保留其值，除非实体也修改了它。既未读取也未写入过的实体会更新每一列。`query()` 读出时缺少部分列的实体只更新发生变化的列，并且在持有每一列之前不会成为其所在行的对象，`find()` 会另行读取该行；`refresh()` 之后，或者它的写入覆盖了每个未读取的列之后，它才持有每一列。
- `save()` 会更新已读取或写入过且有主键的实体；否则插入生成型主键为 null 或未初始化的实体，随后该实体获得其 AUTO_INCREMENT 值，其他实体则会被更新。主键不由 MySQL 生成（以 `#[Id(generated: false)]` 声明）的新实体需要 `insert()`。`CreatedAt` 和 `UpdatedAt` 取条目时区中的当前秒：`insert()` 设置其中没有日期的那些，写入某一列的更新会设置 `UpdatedAt`，除非实体修改了它。
- `isDirty($entity)` 不执行语句，判断实体是否持有其行在上次读取或写入时没有的值；对于从未读取或写入过的实体（例如新建的实体），以及回滚撤销了它的读取或写入之后，结果都为真。`transaction(Note::class, fn () => ...)` 在该类所属条目的事务中运行回调，已有事务时在保存点中运行；回调返回时提交，抛出异常时回滚，并返回其结果或原样传递其异常。
- 关联属性对于 `BelongsTo` 和 `HasOne` 声明为 `?Book`，对于 `HasMany` 声明为 `array`，不带默认值，也不是只读的，在加载之前保持未初始化，因此读取它会抛出 PHP 的 `Error`（must not be accessed before initialization）；`isLoaded($entity, 'author')` 可以判断。`$entities->from(Author::class)->with('books', 'books.chapters', ['profile' => fn (EntityQuery $query) => $query->where('public', true)])->get()` 和 `$entities->load($authors, 'books')` 为每条路径的每个关联、每 1000 个不同的键执行一条语句，并在每个实体上设置该关联，已加载过的也会重新设置；关联实体经由协程的标识映射得到。约束可以添加条件（这些条件在关联的键之下组成一组）、排序、锁以及它自己的关联，但不能有 limit 或 offset（`InvalidEntityQueryException`）；指向的属性不是关联的路径会立即抛出 `EntityMappingException`，关联的键必须是同一列类型的列属性，在关联首次使用时检查。
- 关联不写入任何列，保存实体也从不保存其关联实体：请设置外键属性。修改了键的写入会使不再与键相符的已加载 `BelongsTo` 变为未初始化，`refresh()` 也是如此；键未改变的写入会在执行任何语句之前以 `InvalidEntityArgumentException` 拒绝这样的关联：`Src\Entity\Book::$author holds a related entity, or null, that Src\Entity\Book::$authorId does not name; a relation writes no column, so set the foreign key to change it.`
- `findBy()` 或实体查询的条件值必须与它的列相符，例如整数列要用 int，否则抛出 `InvalidEntityArgumentException`；JSON 列不能作为条件，实体查询只能通过 `whereNull()` 与 null 比较。`findOrFail()` 会抛出 `EntityNotFoundException`，消息为 `No Src\Entity\Note has the id 5.`；`firstOrFail()` 的消息为 `No Src\Entity\Note matches the query.`。JSON 列映射为数组，因此空的 JSON 对象会读成列表。
- `Column(type:)` 指定的列类型通过容器创建，因此可以接收服务；null 永远不会传给它，它抛出的异常原样传出。无效的映射会在首次使用该类时抛出 `SuperKernel\Orm\Exception\EntityMappingException`，数据表不是 `name` 或 `schema.name`、列名含有字母、数字、`_`、`$` 和非 ASCII 字符以外的字符时也是如此；因此 `#[Table('a.b')]` 指的是模式 `a` 中的数据表 `b`。
- 失败的语句会原样抛出 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 的异常：带有 `sqlState` 和 `driverCode` 的 `SuperKernel\Mysql\Exception\MysqlQueryException`，因此针对死锁的重试捕获的类型与使用 SQL 时相同。本包抛出的其他每个异常都实现 `OrmExceptionInterface`，实体查询拒绝参数或无法写出时也是如此，它会在执行任何语句之前报告；列类型、条件回调或关联约束抛出的异常原样传出。
- 实体操作使用协程中其条目的数据库，因此与它共享事务，并且只能在协程中运行。与其他每个实体操作一样，数据库自身的拒绝原样传出：在协程之外是 [`super-kernel/mysql`](https://github.com/super-kernel/mysql) 拒绝借出数据库时使用的 `SuperKernel\Pool\Exception\PoolException`，在另一个协程中或在其协程结束后使用数据库时是它的 `LogicException`。实体查询在 `from()` 构建它时取得数据库，因此请在执行它的协程中构建它。
- 继承 `Model` 的实体与其他实体的映射方式相同，它的每个方法都以自身的类调用 `EntityManager` 中用途相同的方法，因此在一个协程中 `User::find(1) === $entities->find(User::class, 1)`。`Model` 不保存任何状态：每次调用都从 `SuperKernel\Context\ApplicationContext` 此刻持有的容器中取得 `EntityManager`，因此调用 `ApplicationContext::setContainer()` 的测试从下一次调用起就会选用它自己的容器。容器存在之前，调用会原样抛出 `ApplicationContext` 自身的异常，例如在未构建的项目中抛出 `SuperKernel\Context\Exception\ContainerInitializationException`。它的方法都是 final 的，因此实体不能覆盖这些方法，也不能声明同名方法。
- 当创建 `EntityManager` 的容器提供 `Psr\EventDispatcher\EventDispatcherInterface` 时（[`super-kernel/event-dispatcher`](https://github.com/super-kernel/event-dispatcher) 即提供它），`insert()`、`update()`、`delete()` 和 `save()` 会分发实体事件，`EntityManager` 调用与 `Model` 调用都是如此；没有它时不分发任何事件。`EntityInserting` 在插入检查实体或设置时间戳之前分发，`EntityUpdating` 在更新找到待写入的列之后、设置 `UpdatedAt` 之前分发，`EntityDeleting` 在删除之前分发，因此语句按监听器留下的样子写入实体；不写入任何内容的更新不分发事件。语句之前监听器的异常原样传出，而 `$event->veto('Notes are read-only.')` 会让操作改为抛出 `OperationVetoedException`：`The insert of Src\Entity\Note was vetoed: Notes are read-only.` `EntityInserted`、`EntityUpdated` 和 `EntityDeleted` 在条目事务的最外层提交之后分发，事务之外则立即分发，回滚之后（包括回滚到保存点）从不分发；此时失败的监听器会在写入生效之后抛出 `committed` 为 true 的 `SuperKernel\Mysql\Exception\TransactionCallbackException`。`$entities->withoutEvents(fn () => ...)` 在其协程中关闭回调所执行写入的事件，包括它们稍后提交时的事件，并在回调返回或抛出时重新打开；回调启动的协程分发它自己的事件。
- 映射在类首次使用时从类中读取，因此实体类无需构建。`EntityManager` 通过构建元数据被发现：安装本包后请再次运行 `skernel build`，或使用会先进行构建的 `skernel run` 启动。

## 文档

开发者文档介绍了实体映射、实体查询与仓储、关联与预先加载、标识映射与变更跟踪、列类型与时间戳、条件与转换、事务、实体事件、错误消息以及不要这样做的事项：[SuperKernel ORM](https://github.com/super-kernel/.github/blob/main/docs/zh-CN/components/orm.md)。

## 许可证

基于 MIT 许可证发布，详见 [LICENSE](LICENSE)。
