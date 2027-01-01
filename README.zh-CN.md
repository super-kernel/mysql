<p align="right">
  <a href="README.md">English</a> | <strong>中文文档</strong>
</p>

# SuperKernel MySQL

`super-kernel/mysql` 为 SuperKernel 协程提供池化的 MySQL 连接，既可以配合 SQL 与绑定值使用，也可以配合不可变查询构造器使用；[`super-kernel/orm`](https://github.com/super-kernel/orm) 在其上把实体类映射到数据表。

## 安装

```bash
composer require super-kernel/mysql
```

本包需要 `pdo_mysql` 扩展和 `>=6.2.3 <6.3` 的 Swoole 扩展，SKERNEL 会把它们构建进项目的 PHP；连接在启用了 Swoole 套接字钩子的协程中借用。它使用 `super-kernel/pool` 进行池化，使用 `super-kernel/config` 查找配置，并需要 SKERNEL 构建项目。服务器必须是 MySQL 8.0.19 或更高版本。

## 提供的能力

- 声明为 `MysqlConfig` 条目的命名连接设置，其中一个为默认条目。
- `MysqlFactory::get($name)`：返回当前协程的 `Database`，提供带绑定值或由不可变查询构造器构建的 SQL、原生类型的结果行、可嵌套并能在提交或回滚之后运行回调的事务，以及会同时在服务器上终止语句的语句超时。
- 每个配置条目一个连接池，使用其 `PoolOption` 的上限和策略；干净的连接会继续服务下一个协程。
- 协程结束时回滚仍未结束的事务，并废弃链路已断开或被原生使用过的连接。
- 在打开任何连接之前校验主机、端口、数据库、凭据、字符集、排序规则、时区、超时和连接池的等待超时。
- `RollbackScope`：撤销测试在协程数据库上运行的一切，包括代码提交的事务，可配合任何测试框架使用，也可不用测试框架。

它不提供：

- 数据库结构迁移（由 [`super-kernel/mysql-migration`](https://github.com/super-kernel/mysql-migration) 提供），或 MySQL 以外的数据库服务器；
- 映射到数据表的实体（由 [`super-kernel/orm`](https://github.com/super-kernel/orm) 提供）；
- 读写分离、副本或故障转移；
- 静态代理；
- 一次调用执行多条语句，或模拟的预处理语句；
- 在协程、进程或线程之间共享数据库。

## 快速开始

在由 `super-kernel/skeleton` 创建、安装了 `super-kernel/mysql`、并且 MySQL 在 `127.0.0.1:3306` 上为用户 `app` 提供数据库 `app` 的应用中，声明连接。将它保存为 `src/Config/MysqlConfigurations.php`：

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

在协程中使用它。将脚本保存为 `bin/notes.php`：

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

构建项目并运行脚本：

```bash
skernel build
skernel php bin/notes.php
```

它会打印 `Hello from MySQL`。

## 公开接口

| 名称 | 类别 | 用途 |
| --- | --- | --- |
| `SuperKernel\Attribute\Configuration` | 注解 | 声明 `MysqlConfig` 配置源类，并标记每个返回条目的方法，用 `default: true` 标记默认条目。 |
| `SuperKernel\Contract\MultipleConfigInterface` | 接口 | 由其方法返回命名条目的配置源类实现。 |
| `SuperKernel\Mysql\Config\MysqlConfig` | 类 | 一台服务器的连接池选项、主机、端口、数据库、凭据、字符集、排序规则、时区、连接超时和语句超时。 |
| `SuperKernel\Mysql\Factory\MysqlConnectionFactory` | 类 | 放入每个条目的 `PoolOption` 中的连接工厂。 |
| `SuperKernel\Mysql\Factory\MysqlFactory` | 类 | `get($name)` 返回协程针对某个条目的 `Database`。 |
| `SuperKernel\Mysql\Database` | 类 | 在协程的连接上提供 `select()`、`selectOne()`、`scalar()`、`execute()`、`lastInsertId()`、`transaction()`、`beginTransaction()`、`commit()`、`rollBack()`、`afterCommit()`、`afterRollBack()`、`inTransaction()`、`transactionLevel()`、`timeZone()`、`pdo()`，以及开始一个 `QueryBuilder` 的 `table()` 和 `query()`。 |
| `SuperKernel\Mysql\Query\QueryBuilder` | 类 | 协程数据库上的不可变查询：`select()`、`where()` 及其变体、连接、`groupBy()`、`having()`、`orderBy()`、`limit()`、`union()`、加锁、`get()`、`first()`、`value()`、`pluck()`、`count()` 及其他聚合、`paginate()`、`chunkById()`、`lazyById()`、`insert()`、`upsert()`、`update()`、`increment()`、`delete()`、`toSql()` 和 `bindings()`。 |
| `SuperKernel\Mysql\Query\Expression` | 类 | 查询原样写入的、带 `?` 绑定的 SQL 文本，由 `Expression::raw($sql, $bindings)` 创建。 |
| `SuperKernel\Mysql\Query\JoinClause` | 类 | 连接的条件，在其回调中用 `on()`、`orOn()`、`where()` 和 `orWhere()` 构建。 |
| `SuperKernel\Mysql\Query\Page` | 类 | `paginate()` 返回的一页：`items`、`total`、`perPage`、`page` 和 `lastPage()`。 |
| `SuperKernel\Mysql\Testing\RollbackScope` | 类 | `RollbackScope::run($database, $callback)`，或 `begin($database)` 与 `rollBack()`，在一个总会回滚的事务中运行测试对该数据库的操作。 |
| `SuperKernel\Mysql\Pool\MysqlPool` | 类 | 拥有各个连接池；`close()` 关闭所有连接池。 |
| `SuperKernel\Mysql\Config\MysqlOptionLoader` | 类 | `get($name)` 返回经过校验的配置条目。 |
| `SuperKernel\Mysql\Exception\MysqlQueryException` | 异常 | 报告失败的语句，附带其 `sqlState`，以及 `driverCode` 中的 MySQL 错误号。 |
| `SuperKernel\Mysql\Exception\TransactionCallbackException` | 异常 | 报告失败的 `afterCommit` 或 `afterRollBack` 回调，带有 `committed` 和列出每个失败的 `failures`，例如 `The MySQL transaction committed, but 1 afterCommit callback failed; the first failed with: …`。 |

## 需要了解的行为

- 只能在协程中借用数据库；在其他地方，`get()` 会抛出 `SuperKernel\Pool\Exception\PoolException`，消息为 `MySQL connection acquisition requires an active Swoole coroutine.` 在第一次 `get()` 之前不会打开任何连接。
- 只有借助 Swoole 的套接字钩子，PDO 等待 MySQL 时才不会阻塞。`Swoole\Coroutine\run()` 会启用这些钩子，但除非设置另有指定，Swoole 服务器启动的工作进程不带钩子：请在你的 `SwooleServerConfigInterface` 的 `settings()` 中加入 `Swoole\Constant::OPTION_HOOK_FLAGS => SWOOLE_HOOK_ALL`。缺少 TCP 钩子（对 `localhost` 而言是 Unix 套接字钩子）时，连接会抛出 `SuperKernel\Mysql\Exception\MysqlConnectionException`，其消息以 `A coroutine can use MySQL only with Swoole's socket hooks` 开头。
- 协程对每个条目持有一个 `Database`，也就是一个连接，直到协程结束；之后干净的连接会归还给连接池，而仍有未结束事务的连接（关闭时会回滚该事务）、链路已断开的连接和调用过 `pdo()` 的连接都会被关闭。断开的连接要到之后的协程才会被替换，因此长时间运行的协程（例如消费循环）应当在短命的子协程中借用。
- 由 `$database->table('orders')` 开始的查询运行在该 `Database` 上，因此与协程共享连接和事务。每个构建方法都返回一个新查询，旧查询保持不变：请保留结果，例如 `$query = $query->where(...)`。值始终以绑定方式传递。列可以是名称、`table.column`、`table.*` 或 `*`，可带 `AS alias`；其他 SQL 文本必须写成 `Expression`，否则会抛出 `InvalidArgumentException`。与 `null` 比较同样会抛出该异常，因为它不匹配任何行：请使用 `whereNull()`。没有条件的 `update()`、`increment()`、`decrement()` 和 `delete()` 会抛出 `LogicException`，消息为 `A MySQL update or delete without a condition needs ->all().`，除非调用了 `all()`。`offset()` 需要 `limit()`。`union()` 中的每个查询保留自己的排序和限制；要对合并后的行排序，请通过 `fromSub()`。`chunkById()` 和 `lazyById()` 会自行排序和限制查询。`upsert()` 写出以插入行为别名的 `INSERT ... ON DUPLICATE KEY UPDATE`，这是 MySQL 8.0.19 引入的写法：在其更新的 `Expression` 中，不加限定的列是该行的当前值，与 `update()` 中相同；`new_<column>` 是语句为该列插入的值，每一行各用自己的值，因此 `Expression::raw('total + new_total')` 会加上每一行插入的 total。如果表中也有名为 `new_<column>` 的列，MySQL 会拒绝这个有歧义的名称；此时请写成 `superkernel_row.new_<column>`。
- `Database` 属于它的协程：在其他协程中使用它会抛出 `LogicException`，消息为 `The MySQL database belongs to another coroutine; get one in this coroutine from MysqlFactory.`；它的协程结束之后再使用，消息为 `The MySQL session has already finished.`
- SQL 留在会话中的状态，例如用户变量、`SET SESSION` 的值、临时表和锁，会随连接留给之后借用它的协程；请在协程结束之前撤销它，或者通过 `pdo()` 修改会话，这样连接会被废弃。
- MySQL 会预处理每一条语句，每次调用执行一条。绑定值是对应 `?` 的列表或对应 `:name` 的映射，取值可以是 `null`、标量、`DateTimeInterface` 值，以及按其值发送的 `BackedEnum` 成员；浮点数必须是有限值。日期按条目的 `timezone` 交换，没有设置时按 PHP 的默认时区，即 `Database::timeZone()` 返回的时区。结果行中的整数和浮点数是原生类型，DECIMAL、日期时间和 JSON 列是字符串。`execute()` 返回发生变化的行数。语句失败时抛出 `MysqlQueryException`。
- 当服务器自行结束事务时，例如发生死锁或执行了会隐式提交的语句，该事务之后的语句、保存点和提交都会抛出 SQLSTATE 为 `25000` 的 `MysqlQueryException`，直到它回滚到开始之处。`transaction()` 的回调只能提交或回滚它自己开始的事务，否则 `transaction()` 会抛出 `LogicException`。
- `afterCommit($callback)` 在最外层事务提交之后运行回调，在事务之外则立即运行；`afterRollBack($callback)` 在当前这一层在此被回滚时运行回调，或者在协程结束而这一层仍未结束时运行；服务器结束了事务或提交超时之后，这一层同样要在此回滚，因此即使服务器已经提交了这些行，它的回调也会运行。在事务之外它会被忽略。在保存点中添加的回调会在保存点释放时交给外层，回滚则丢弃这一层的 `afterCommit` 回调。每个回调都会运行，即使之前的回调失败；这些失败会合并为一个 `TransactionCallbackException` 抛出：提交之后由 `commit()` 和 `transaction()` 抛出，在事务之外由 `afterCommit()` 抛出，由 `rollBack()` 抛出（除非回滚本身失败），协程结束时由连接池的下一次借用或 `MysqlPool::close()` 抛出；`transaction()` 报告结束它的那个失败，而不是其回滚回调的失败。它的 `committed` 表明事务是否已提交，`failures` 按顺序列出每个失败。它不是 `MysqlQueryException`，因此重试死锁事务的循环永远不会再次运行一个已提交的事务。
- `RollbackScope::run($database, fn(Database $database) => ...)` 在任何其他事务之外开启一个事务，运行回调，然后回滚它运行过的一切，回调失败时也是如此；`begin()` 和 `rollBack()` 分两步做同样的事。在同一协程中获取同一条目数据库的代码都运行在该作用域之内，并且看不到这个事务：`inTransaction()` 为 false，`transactionLevel()` 为 0，`commit()` 和 `rollBack()` 会抛出 `No MySQL transaction is active.`；代码自己的事务成为行为与事务一致的保存点，因此 `afterCommit` 回调会在其中最外层的事务提交时运行，在它们之外则立即运行。随后作用域的回滚会撤销这些提交，并在仍未结束的事务的回调之后，运行在代码事务之外添加的、以及由其提交保留下来的 `afterRollBack` 回调。在事务或另一个作用域之内开启作用域会抛出 `LogicException`。其他协程看不到作用域写入的内容，它持有的锁会一直保持到它回滚为止。会隐式提交的语句（例如 `CREATE TABLE`）会提交作用域在它之前运行的内容：之后的语句会抛出 SQLSTATE `25000`，回滚也会抛出，消息为 `The MySQL server ended the rollback scope's transaction, such as on a deadlock or with a statement that commits implicitly; what the scope ran before an implicit commit stays committed.` 请在作用域开始之前创建数据表。
- 语句最长可能等待 PHP 的 `mysqlnd.net_read_timeout`，默认为一天，除非条目设置了以秒为单位的 `statementTimeout`，例如 `statementTimeout: 30.0`，或者调用自带超时，例如 `$database->select($sql, $bindings, timeout: 300.0)`。条目的超时也适用于开始、提交和回滚事务。超过时限的语句会抛出 SQLSTATE 为 `HYT00` 的 `MysqlQueryException`；它的连接会被关闭，事务随之回滚，并由另一个短暂的连接在服务器上终止该语句。该协程不会得到新的连接；事务之外的写入或提交仍有可能已经生效，重复执行之前请先检查。
- 未知名称会抛出 `SuperKernel\Config\Exception\ConfigurationNotFoundException`，消息中给出该名称，例如 `No MySQL configuration item is named "reporting".`；无效的设置会在创建连接池之前抛出 `SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException`，例如 `The MySQL TCP port must be between 1 and 65535.`
- 在协程中调用 `MysqlPool::close()` 之后，每次借用都会抛出 `The MySQL pool is closed.` 配置条目从构建元数据中发现：添加、删除或修改它们之后，请重新运行 `skernel build`，或者用会先构建的 `skernel run` 启动。

## 文档

开发者文档介绍了配置条目、SQL 与绑定值、事务、连接复用、服务器中的套接字钩子、错误消息以及不要这样做的事项：[SuperKernel MySQL](https://github.com/super-kernel/.github/blob/main/docs/zh-CN/components/mysql.md)。

## 许可证

基于 MIT 许可证发布，详见 [LICENSE](LICENSE)。
