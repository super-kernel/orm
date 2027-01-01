<p align="right">
  <strong>English</strong> | <a href="README.zh-CN.md">中文文档</a>
</p>

# SuperKernel ORM

`super-kernel/orm` maps classes to database tables with attributes and reads and writes them as entities, on the pooled MySQL connections of [`super-kernel/mysql`](https://github.com/super-kernel/mysql).

## Installation

```bash
composer require super-kernel/orm
```

The package runs on [`super-kernel/mysql`](https://github.com/super-kernel/mysql): it uses its configuration items, pool, and transactions, and so needs its `pdo_mysql` and Swoole `>=6.2.3 <6.3` extensions and a MySQL 8.0.19 or later server. MySQL is the only database it supports. It needs SKERNEL to build the project. Its entity events need a PSR-14 event dispatcher in the application container, such as [`super-kernel/event-dispatcher`](https://github.com/super-kernel/event-dispatcher).

## What it provides

- `EntityManager`, which finds, counts, saves, deletes, refreshes, and detaches objects mapped by the `Table`, `Column`, and `Id` attributes, and turns the rows of any SQL into such objects, with one object per row in each coroutine and updates that write only the columns that changed, for entities of any configuration item that `Table(connection:)` chooses, on the coroutine's database of that item and so in its transaction.
- `Model`, an Active Record base class: an entity that extends it reads and writes itself, as `User::find(1)` and `$user->save()`, through the same `EntityManager`, so that both ways share entities, change tracking, relations, and transactions.
- Entity queries and repositories that filter, order, lock, and page by property name, with criteria checked against their columns, so that MySQL never converts a value before comparing it.
- Typed properties as columns: `int`, `float`, `string`, `bool`, `array` for JSON, `DateTimeImmutable` in the item's time zone, backed enums, and any other type through a column type class of your own; `CreatedAt` and `UpdatedAt` timestamps; and ids that MySQL generates with AUTO_INCREMENT or that the application assigns.
- `BelongsTo`, `HasOne`, and `HasMany` relations, loaded eagerly by `with()` or `load()` with one statement for each relation, nested paths and constraints included, so that no property access runs a statement.
- PSR-14 events around every insert, update, and delete when the application has an event dispatcher: `EntityInserting`, `EntityUpdating`, and `EntityDeleting` before the statement, which a listener may veto, and `EntityInserted`, `EntityUpdated`, and `EntityDeleted` once the write is committed, never after a rollback.

It does not provide:

- databases other than MySQL, or schema migrations, which [`super-kernel/mysql-migration`](https://github.com/super-kernel/mysql-migration) provides;
- lazy loading, many-to-many relations, saving related entities with their owner, composite keys, or inheritance between entities;
- updates or deletes of many rows through an entity query, or a unit of work that defers writes: each write runs at once;
- hooks in entity methods or observers registered on a class: entity events reach PSR-14 listeners, such as those that [`super-kernel/event-dispatcher`](https://github.com/super-kernel/event-dispatcher) finds through `#[Listener]`.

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
skernel php bin/notes.php
```

It prints `Hello from MySQL`.

## Public surface

| Name | Kind | Purpose |
| --- | --- | --- |
| `SuperKernel\Orm\EntityManager` | Class | `find()`, `findOrFail()`, `findOneBy()`, `findBy()`, `count()`, `query()`, `from()`, `repository()`, `save()`, `insert()`, `update()`, `delete()`, `refresh()`, `isDirty()`, `detach()`, `clear()`, and `transaction()` for entities, `load()` and `isLoaded()` for their relations, and `withoutEvents()` for their events. |
| `SuperKernel\Orm\Model` | Class | The base class of an entity that reads and writes itself: static `find()`, `findOrFail()`, `findOneBy()`, `findBy()`, `count()`, `query()` for an entity query, and `transaction()`, and `save()`, `insert()`, `update()`, `delete()`, `refresh()`, `detach()`, `isDirty()`, `load()`, and `isLoaded()` on the entity. |
| `SuperKernel\Orm\EntityQuery` | Class | An immutable query of one entity class from `from()`: `where()` and its variants by property name, `orderBy()`, `limit()`, `offset()`, locks, `with()` for relations, `get()`, `first()`, `firstOrFail()`, `count()`, `exists()`, and `paginate()`. |
| `SuperKernel\Orm\Repository` | Class | The reads of one entity class from `repository()`: `find()`, `findOrFail()`, `findOneBy()`, `findBy()`, `count()`, and `query()`. |
| `SuperKernel\Orm\Page` | Class | One page from `paginate()`: `items`, `total`, `perPage`, `page`, and `lastPage()`. |
| `SuperKernel\Orm\Attribute\Table` | Attribute | Maps an entity class to a table, or `schema.table`, and with `connection:` to a named item. |
| `SuperKernel\Orm\Attribute\Column` | Attribute | Maps a property to a column, named after the property unless a name is given, and with `type:` converted by a column type class. |
| `SuperKernel\Orm\Attribute\Id` | Attribute | Marks the id column; `generated: false` declares an id that MySQL does not generate. |
| `SuperKernel\Orm\Attribute\BelongsTo` | Attribute | Relates an entity to the one entity that its foreign key property names, such as a book to its author; `ownerKey:` names a property of the related entity other than its id. |
| `SuperKernel\Orm\Attribute\HasOne` | Attribute | Relates an entity to the one entity whose foreign key property names it, such as an author to their profile; `ownerKey:` names a property of this entity other than its id. |
| `SuperKernel\Orm\Attribute\HasMany` | Attribute | Relates an entity to the list of entities whose foreign key property names it, such as an author to their books; `ownerKey:` as for `HasOne`. |
| `SuperKernel\Orm\Attribute\CreatedAt` | Attribute | Marks the date column that `insert()` sets when it holds no date. |
| `SuperKernel\Orm\Attribute\UpdatedAt` | Attribute | Marks the date column that `insert()` sets when it holds no date, and every update that writes another column. |
| `SuperKernel\Orm\Contract\ColumnTypeInterface` | Interface | Converts a column's values with `toProperty()`, `toDatabase()`, and `toCriterion()`, each given a `SuperKernel\Orm\ColumnContext` with the `property`, `column`, and `timeZone`. |
| `SuperKernel\Orm\Event\EntityInserting` | Event | Dispatched before an insert checks and writes the entity; a listener may still set properties, or `veto()` the insert. |
| `SuperKernel\Orm\Event\EntityInserted` | Event | Dispatched once an inserted row is committed; the entity holds its id. |
| `SuperKernel\Orm\Event\EntityUpdating` | Event | Dispatched before an update's statement with the `changedProperties` it found to write; a listener may change more properties, which are written too, or `veto()` the update. |
| `SuperKernel\Orm\Event\EntityUpdated` | Event | Dispatched once an updated row is committed, with the `changedProperties` that the update wrote. |
| `SuperKernel\Orm\Event\EntityDeleting` | Event | Dispatched before a delete's statement; a listener may `veto()` the delete. |
| `SuperKernel\Orm\Event\EntityDeleted` | Event | Dispatched once a deleted row is committed. |
| `SuperKernel\Orm\Event\EntityEvent` | Event | The base class of the six events, holding the `entity`; a listener of it receives all six. |
| `SuperKernel\Orm\Event\VetoableEntityEvent` | Event | The base class of the three events before a statement: `veto(string $reason)`, `vetoReason()`, and PSR-14's `isPropagationStopped()`. |
| `SuperKernel\Orm\Exception\OperationVetoedException` | Exception | Reports an insert, update, or delete that a listener vetoed before its statement, with the vetoed `event`; it extends PHP's `RuntimeException`. |
| `SuperKernel\Orm\Exception\EntityNotFoundException` | Exception | Reports that `findOrFail()`, `firstOrFail()`, or `refresh()` found no row. |
| `SuperKernel\Orm\Exception\EntityMappingException` | Exception | Reports an invalid mapping, or a value that its column cannot hold. |
| `SuperKernel\Orm\Exception\InvalidEntityArgumentException` | Exception | Reports a refused argument, such as a criterion that does not suit its column; it extends PHP's `InvalidArgumentException`. |
| `SuperKernel\Orm\Exception\InvalidEntityQueryException` | Exception | Reports an entity query that cannot be written, such as an offset without a limit; it extends PHP's `LogicException`. |
| `SuperKernel\Orm\Exception\OrmExceptionInterface` | Interface | Implemented by every exception that the package raises itself. |

## Behavior to know

- Within a coroutine, each item keeps one object per row: `find()` of a row already read or written runs no statement, and every read returns that object as it is, keeping unsaved changes and ignoring what SQL changed since; `refresh()` reads the row again, or raises `EntityNotFoundException` with `The Src\Entity\Note to refresh no longer has its row.` `detach()` forgets one entity, `clear()` every entity of the coroutine, and `clear('archive')` those of one item, as a long-running coroutine does to free memory. Every other coroutine, a child coroutine included, has its own objects. A rollback, also to a savepoint, of a transaction in which the coroutine read or wrote entities of the item forgets every entity of the item, and their next update writes every column they read again; a rollback of one in which it did neither keeps them.
- `update()` and `save()` write only the columns that changed since the entity was last read or written, and run no statement when none changed, so a column that SQL changed meanwhile keeps its value unless the entity changed it too. An entity that was neither read nor written updates every column. An entity that `query()` read without all its columns updates only the columns that changed, and stays apart from the object of its row, which `find()` reads, until it holds every column: after `refresh()`, or once its writes covered every column that it did not read.
- `save()` updates an entity that was read or written and has an id; otherwise it inserts one whose generated id is null or not initialized, which then receives its AUTO_INCREMENT value, and updates any other. A new entity whose id MySQL does not generate, declared with `#[Id(generated: false)]`, needs `insert()`. `CreatedAt` and `UpdatedAt` take the current second in the item's time zone: `insert()` sets each that holds no date, and an update that writes a column sets `UpdatedAt` unless the entity changed it.
- `isDirty($entity)` tells, without a statement, whether an entity holds a value that its row did not hold when it was last read or written; it is true for an entity that was never read or written, such as a new one, and after a rollback undid its reads or writes. `transaction(Note::class, fn () => ...)` runs the callback in a transaction of the class's item, or in a savepoint when one is active, commits when it returns, rolls back when it throws, and returns its result or lets its failure pass unchanged.
- A relation property is typed `?Book` for `BelongsTo` and `HasOne`, or `array` for `HasMany`, with no default and not readonly, and stays uninitialized until loaded, so reading it raises PHP's `Error` "must not be accessed before initialization"; `isLoaded($entity, 'author')` tells. `$entities->from(Author::class)->with('books', 'books.chapters', ['profile' => fn (EntityQuery $query) => $query->where('public', true)])->get()` and `$entities->load($authors, 'books')` run one statement for each relation of each path and each 1000 distinct keys, and set the relation on every entity, again when it was loaded; the related entities come through the coroutine's identity map. A constraint may add conditions, which form one group under the relation's key, orders, a lock, and relations of its own, but no limit or offset (`InvalidEntityQueryException`); a path that names no relation raises `EntityMappingException` at once, and a relation's keys must be column properties of one column type, checked when it is first used.
- A relation writes no column, and saving an entity never saves its related entities: set the foreign key property. A write that changes the key leaves a loaded `BelongsTo` that it no longer names uninitialized, as `refresh()` does, and a write that leaves the key unchanged refuses such a relation before any statement with `InvalidEntityArgumentException`: `Src\Entity\Book::$author holds a related entity, or null, that Src\Entity\Book::$authorId does not name; a relation writes no column, so set the foreign key to change it.`
- A criterion of `findBy()` or an entity query must suit its column, such as an int for an integer column, or it raises `InvalidEntityArgumentException`; a JSON column cannot be a criterion, and an entity query compares with null only through `whereNull()`. `findOrFail()` raises `EntityNotFoundException` with `No Src\Entity\Note has the id 5.`, and `firstOrFail()` with `No Src\Entity\Note matches the query.` A JSON column maps to an array, so an empty JSON object reads as a list.
- A column type named by `Column(type:)` is created through the container, so it may take services; null never reaches it, and the exceptions that it throws pass unchanged. An invalid mapping raises `SuperKernel\Orm\Exception\EntityMappingException` when the class is first used, as does a table other than `name` or `schema.name`, or a column whose name holds more than letters, digits, `_`, `$`, and non-ASCII characters; so `#[Table('a.b')]` names the table `b` of the schema `a`.
- A failing statement raises the exception of [`super-kernel/mysql`](https://github.com/super-kernel/mysql) unchanged: `SuperKernel\Mysql\Exception\MysqlQueryException` with its `sqlState` and `driverCode`, so a retry on a deadlock catches the same type as with SQL. Every other exception that the package raises implements `OrmExceptionInterface`, also when an entity query refuses an argument or cannot be written, which it reports before any statement runs; what a column type, a condition callback, or a relation constraint throws passes unchanged.
- Entity operations use the coroutine's database of their item and so share its transaction, and run only inside a coroutine. The database's own refusals pass unchanged, as for every other entity operation: outside a coroutine the `SuperKernel\Pool\Exception\PoolException` with which [`super-kernel/mysql`](https://github.com/super-kernel/mysql) refuses to lend a database, and its `LogicException` for a database used in another coroutine or after its coroutine ended. An entity query takes the database when `from()` builds it, so build it in the coroutine that runs it.
- An entity that extends `Model` is mapped as any other, and each of its methods calls the `EntityManager` method of the same purpose with its class, so `User::find(1) === $entities->find(User::class, 1)` within a coroutine. `Model` keeps no state: each call takes the `EntityManager` from the container that `SuperKernel\Context\ApplicationContext` holds at that moment, so a test that calls `ApplicationContext::setContainer()` selects its own from the next call on. Before a container exists, the call raises `ApplicationContext`'s own exception unchanged, such as `SuperKernel\Context\Exception\ContainerInitializationException` in a project that was not built. Its methods are final, so an entity cannot override them or declare methods of their names.
- When the container that creates `EntityManager` provides `Psr\EventDispatcher\EventDispatcherInterface`, as [`super-kernel/event-dispatcher`](https://github.com/super-kernel/event-dispatcher) does, `insert()`, `update()`, `delete()`, and `save()` dispatch entity events, from `EntityManager` and `Model` calls alike; without one they dispatch nothing. `EntityInserting` comes before the insert checks the entity or sets its timestamps, `EntityUpdating` once an update found columns to write and before it sets `UpdatedAt`, and `EntityDeleting` before the delete, so the statement writes the entity as the listeners left it, and an update that writes nothing dispatches no event. A listener's exception passes unchanged before any statement, and `$event->veto('Notes are read-only.')` makes the operation raise `OperationVetoedException` instead: `The insert of Src\Entity\Note was vetoed: Notes are read-only.` `EntityInserted`, `EntityUpdated`, and `EntityDeleted` follow after the outermost commit of the item's transaction, or at once outside one, and never after a rollback, also to a savepoint; a listener that fails then raises `SuperKernel\Mysql\Exception\TransactionCallbackException` with `committed` true, after the write stood. `$entities->withoutEvents(fn () => ...)` switches off the events of the writes that the callback runs in its coroutine, also when they commit later, and switches them on when it returns or throws; a coroutine that the callback starts dispatches its own.
- A mapping is read from the class when it is first used, so entity classes need no build. `EntityManager` is found in the build metadata: run `skernel build` again after installing the package, or start with `skernel run`, which builds first.

## Documentation

The developer documentation covers entity mapping, entity queries and repositories, relations and eager loading, the identity map and change tracking, column types and timestamps, criteria and conversions, transactions, entity events, the error messages, and what not to do: [SuperKernel ORM](https://github.com/super-kernel/.github/blob/main/docs/en/components/orm.md).

## License

Released under the MIT License. See [LICENSE](LICENSE).
