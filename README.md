<p align="right">
  <strong>English</strong> | <a href="README.zh-CN.md">中文文档</a>
</p>

# SuperKernel MySQL

`super-kernel/mysql` gives SuperKernel coroutines pooled MySQL connections, used with SQL and bound values or with an immutable query builder; [`super-kernel/orm`](https://github.com/super-kernel/orm) maps entity classes to tables on them.

## Installation

```bash
composer require super-kernel/mysql
```

The package needs the `pdo_mysql` extension and the Swoole extension `>=6.2.3 <6.3`, which SKERNEL builds into the project's PHP; connections are borrowed inside coroutines that run with Swoole's socket hooks. It uses `super-kernel/pool` for pooling and `super-kernel/config` to find the configuration, and needs SKERNEL to build the project. The server must be MySQL 8.0.19 or later.

## What it provides

- Named connection settings declared as `MysqlConfig` items, one of them the default.
- `MysqlFactory::get($name)`, which returns the current coroutine's `Database`: SQL with bound values or built by an immutable query builder, rows in native types, nested transactions with callbacks after their commit or rollback, and statement timeouts that also end the statement at the server.
- One pool per configuration item, with the limits and policies of its `PoolOption`; a clean connection serves the next coroutine.
- Rollback of a transaction left open, and retirement of a connection that lost its link or was used natively, when its coroutine ends.
- Validation of host, port, database, credentials, charset, collation, time zone, timeouts, and the pool's wait timeout before any connection is opened.
- `RollbackScope`, which undoes everything a test runs on a coroutine's database, the transactions that the code commits included, with any test framework or none.

It does not provide:

- schema migrations, which [`super-kernel/mysql-migration`](https://github.com/super-kernel/mysql-migration) provides, or database servers other than MySQL;
- entities mapped to tables, which [`super-kernel/orm`](https://github.com/super-kernel/orm) provides;
- read/write splitting, replicas, or failover;
- a static proxy;
- several statements in one call, or emulated prepared statements;
- sharing of a database between coroutines, processes, or threads.

## Quick start

In an application created from `super-kernel/skeleton` with `super-kernel/mysql` installed and MySQL serving the database `app` to the user `app` on `127.0.0.1:3306`, declare the connection. Save it as `src/Config/MysqlConfigurations.php`:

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

Use it inside a coroutine. Save the script as `bin/notes.php`:

```php
<?php

declare(strict_types=1);

use SuperKernel\Context\ApplicationContext;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;

use function Swoole\Coroutine\run;

require dirname(__DIR__) . '/vendor/autoload.php';

run(static function (): void {
    $container = ApplicationContext::getContainer();
    $database = $container->get(MysqlFactory::class)->get();
    $database->execute('CREATE TABLE IF NOT EXISTS notes (id INT AUTO_INCREMENT PRIMARY KEY, text VARCHAR(200) NOT NULL)');

    $id = (int) $database->table('notes')->insertGetId([
        'text' => 'Hello from MySQL',
    ]);

    echo $database->table('notes')->where('id', $id)->value('text'), PHP_EOL;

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
| `SuperKernel\Attribute\Configuration` | Attribute | Declares the `MysqlConfig` source class and marks each method that returns an item, with `default: true` for the default. |
| `SuperKernel\Contract\MultipleConfigInterface` | Interface | Implemented by the source class whose methods return named items. |
| `SuperKernel\Mysql\Config\MysqlConfig` | Class | One server's pool option, host, port, database, credentials, charset, collation, time zone, connect timeout, and statement timeout. |
| `SuperKernel\Mysql\Factory\MysqlConnectionFactory` | Class | The connection factory to put in each item's `PoolOption`. |
| `SuperKernel\Mysql\Factory\MysqlFactory` | Class | `get($name)` returns the coroutine's `Database` for an item. |
| `SuperKernel\Mysql\Database` | Class | `select()`, `selectOne()`, `scalar()`, `execute()`, `lastInsertId()`, `transaction()`, `beginTransaction()`, `commit()`, `rollBack()`, `afterCommit()`, `afterRollBack()`, `inTransaction()`, `transactionLevel()`, `timeZone()`, `pdo()`, and `table()` and `query()`, which start a `QueryBuilder`, on the coroutine's connection. |
| `SuperKernel\Mysql\Query\QueryBuilder` | Class | An immutable query of the coroutine's database: `select()`, `where()` and its variants, joins, `groupBy()`, `having()`, `orderBy()`, `limit()`, `union()`, locks, `get()`, `first()`, `value()`, `pluck()`, `count()` and other aggregates, `paginate()`, `chunkById()`, `lazyById()`, `insert()`, `upsert()`, `update()`, `increment()`, `delete()`, `toSql()`, and `bindings()`. |
| `SuperKernel\Mysql\Query\Expression` | Class | SQL text with `?` bindings that a query writes as it is, from `Expression::raw($sql, $bindings)`. |
| `SuperKernel\Mysql\Query\JoinClause` | Class | The condition of a join, built in its callback with `on()`, `orOn()`, `where()`, and `orWhere()`. |
| `SuperKernel\Mysql\Query\Page` | Class | One page from `paginate()`: `items`, `total`, `perPage`, `page`, and `lastPage()`. |
| `SuperKernel\Mysql\Testing\RollbackScope` | Class | `RollbackScope::run($database, $callback)`, or `begin($database)` and `rollBack()`, runs a test's work on the database in a transaction that is always rolled back. |
| `SuperKernel\Mysql\Pool\MysqlPool` | Class | Owns the pools; `close()` shuts every pool down. |
| `SuperKernel\Mysql\Config\MysqlOptionLoader` | Class | `get($name)` returns a validated configuration item. |
| `SuperKernel\Mysql\Exception\MysqlQueryException` | Exception | Reports a failed statement with its `sqlState` and MySQL error number in `driverCode`. |
| `SuperKernel\Mysql\Exception\TransactionCallbackException` | Exception | Reports failed `afterCommit` or `afterRollBack` callbacks, with `committed` and every failure in `failures`, such as `The MySQL transaction committed, but 1 afterCommit callback failed; the first failed with: …`. |

## Behavior to know

- Databases are borrowed only inside a coroutine; elsewhere `get()` raises `SuperKernel\Pool\Exception\PoolException` with `MySQL connection acquisition requires an active Swoole coroutine.` No connection is opened before the first `get()`.
- PDO waits for MySQL without blocking only through Swoole's socket hooks. `Swoole\Coroutine\run()` enables them, but a Swoole server starts its workers without them unless its settings say otherwise: add `Swoole\Constant::OPTION_HOOK_FLAGS => SWOOLE_HOOK_ALL` to the `settings()` of your `SwooleServerConfigInterface`. Without the TCP hook, or the Unix socket hook for `localhost`, connecting raises `SuperKernel\Mysql\Exception\MysqlConnectionException` with a message that starts `A coroutine can use MySQL only with Swoole's socket hooks`.
- A coroutine holds one `Database`, and so one connection, per item until it ends; a clean connection then returns to the pool, while one with a transaction left open, which closing rolls back, one that lost its link, and one whose `pdo()` was taken are closed. A lost connection is replaced only in a later coroutine, so a long-running coroutine, such as a consumer loop, should borrow in short-lived child coroutines.
- A query from `$database->table('orders')` runs on that `Database`, so it shares the coroutine's connection and transaction. Every building method returns a new query and leaves the old one unchanged: keep the result, as in `$query = $query->where(...)`. Values are always bound. A column is a name, `table.column`, `table.*`, or `*`, optionally with `AS alias`, and other SQL text must be an `Expression`; anything else raises `InvalidArgumentException`. So does a comparison with `null`, which matches no row: use `whereNull()`. `update()`, `increment()`, `decrement()`, and `delete()` without a condition raise `LogicException` with `A MySQL update or delete without a condition needs ->all().` unless `all()` is called. An `offset()` needs a `limit()`. Each query of a `union()` keeps its own order and limit; order the united rows through `fromSub()`. `chunkById()` and `lazyById()` order and limit the query themselves. `upsert()` writes `INSERT ... ON DUPLICATE KEY UPDATE` with the inserted row as an alias, as MySQL 8.0.19 introduced: in an `Expression` of its update, an unqualified column is the row's current value, as in `update()`, and `new_<column>` is the value that the statement inserts for that column, each row its own, so `Expression::raw('total + new_total')` adds every row's inserted total. In a table that also has a column named `new_<column>`, MySQL refuses the ambiguous name; write `superkernel_row.new_<column>` there.
- A `Database` belongs to its coroutine: in another coroutine it raises `LogicException` with `The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.`, and after its coroutine ends with `The MySQL session has already finished.`
- What SQL leaves in a session, such as user variables, `SET SESSION` values, temporary tables, and locks, stays with the connection for the coroutines that borrow it next; undo it before the coroutine ends, or change the session through `pdo()`, which retires the connection.
- MySQL prepares every statement, one per call. Bindings are a list for `?` or a map for `:name` of `null`, scalars, `DateTimeInterface` values, and `BackedEnum` cases, sent as their values; a float must be finite. Dates are exchanged in the item's `timezone`, or in PHP's default zone without one, as `Database::timeZone()` returns. Rows hold integers and floats natively, and DECIMAL, date and time, and JSON columns as strings. `execute()` returns the number of rows that changed. A failed statement raises `MysqlQueryException`.
- When the server ends a transaction itself, as on a deadlock or with a statement that commits implicitly, its later statements, savepoints, and commit raise `MysqlQueryException` with SQLSTATE `25000` until it is rolled back to where it began. A `transaction()` callback must commit or roll back only the transactions it begins, or `transaction()` raises `LogicException`.
- `afterCommit($callback)` runs the callback once the outermost transaction commits, and at once outside a transaction; `afterRollBack($callback)` runs it when the level that is active now is rolled back here, or when the coroutine ends with the level open; a level is rolled back here also after the server ended the transaction or a commit timed out, so its callbacks run even when the server committed the rows. Outside a transaction it is ignored. A callback added in a savepoint passes to the enclosing level when the savepoint is released, and a rollback drops the level's `afterCommit` callbacks. Every callback runs, also after one fails, and the failures are raised together as one `TransactionCallbackException`: by `commit()` and `transaction()` after the commit, by `afterCommit()` outside a transaction, by `rollBack()` unless the rollback itself failed, and by the pool's next borrow or `MysqlPool::close()` when the coroutine ended; `transaction()` reports the failure that ended it instead of its rollback callbacks'. Its `committed` says whether the transaction committed and its `failures` lists every failure in order. It is no `MysqlQueryException`, so a loop that retries a deadlocked transaction never runs a committed one again.
- `RollbackScope::run($database, fn(Database $database) => ...)` opens a transaction outside any other, runs the callback, and rolls back whatever it ran, also when it fails; `begin()` and `rollBack()` do the same in two steps. Code that gets the same item's database in the same coroutine runs inside the scope, and sees it as no transaction: `inTransaction()` is false and `transactionLevel()` 0, `commit()` and `rollBack()` raise `No MySQL transaction is active.`, and its own transactions become savepoints that behave as transactions, so `afterCommit` callbacks run when the outermost of them commits, or at once outside them. The scope's rollback then undoes those commits and runs the `afterRollBack` callbacks added outside the code's transactions or kept by their commits, after those of transactions still open. A scope opened inside a transaction or another scope raises `LogicException`. Other coroutines do not see what the scope writes, and its locks stay held until it rolls back. A statement that commits implicitly, such as `CREATE TABLE`, commits what the scope ran before it: later statements raise SQLSTATE `25000`, and so does the rollback, with `The MySQL server ended the rollback scope's transaction, such as on a deadlock or with a statement that commits implicitly; what the scope ran before an implicit commit stays committed.` Create tables before the scope begins.
- A statement may wait for PHP's `mysqlnd.net_read_timeout`, a day by default, unless the item sets a `statementTimeout` in seconds, such as `statementTimeout: 30.0`, or the call its own, such as `$database->select($sql, $bindings, timeout: 300.0)`. The item's timeout also covers beginning, committing, and rolling back a transaction. A statement that takes longer raises `MysqlQueryException` with SQLSTATE `HYT00`; its connection is closed, which rolls back its transaction, and a short-lived second connection ends the statement at the server. The coroutine gets no new connection, and a write outside a transaction, or a commit, can still have taken effect, so check before repeating it.
- An unknown name raises `SuperKernel\Config\Exception\ConfigurationNotFoundException` that names it, such as `No MySQL configuration item is named "reporting".`; invalid settings raise `SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException`, for example `The MySQL TCP port must be between 1 and 65535.`, before a pool is created.
- After `MysqlPool::close()`, which runs inside a coroutine, every borrow raises `The MySQL pool is closed.` Configuration items are found in the build metadata: run `skernel build` again after adding, removing, or changing them, or start with `skernel run`, which builds first.

## Documentation

The developer documentation covers configuration items, SQL and bindings, transactions, connection reuse, socket hooks in servers, the error messages, and what not to do: [SuperKernel MySQL](https://github.com/super-kernel/.github/blob/main/docs/en/components/mysql.md).

## License

Released under the MIT License. See [LICENSE](LICENSE).
