<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use SuperKernel\Mysql\Connection\ServerThread;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use Throwable;

use function hrtime;

/** Covers that ending a server thread never reaches a connection that only shares its id. */
final class ServerThreadTest extends CoroutineTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testEndsTheThreadOnlyOnTheServerThatReportedIt(): void
    {
        $config = MysqlServer::config();
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($pool, $config): void {
            try {
                $database = $pool->get($config);
                $id = (int) $database->scalar('SELECT CONNECTION_ID()');
                $server = (string) $database->scalar('SELECT @@server_uuid');

                new ServerThread($id, '00000000-0000-0000-0000-000000000000', hrtime(true))->kill($config);
                self::assertSame(1, $database->scalar('SELECT 1'), 'Another server may hold the same id.');

                // Ten years ago no test server was up yet, as if it had restarted since it reported the id.
                new ServerThread($id, $server, hrtime(true) - 315_360_000_000_000_000)->kill($config);
                self::assertSame(1, $database->scalar('SELECT 1'), 'A restarted server gives the id out again.');

                new ServerThread($id, $server, hrtime(true))->kill($config);

                try {
                    $database->scalar('SELECT 1');
                    self::fail('The thread must have ended.');
                } catch (MysqlQueryException $exception) {
                    self::assertContains($exception->driverCode, [
                        2006,
                        2013,
                    ]);
                }
            } finally {
                $pool->close();
            }
        });
    }
}
