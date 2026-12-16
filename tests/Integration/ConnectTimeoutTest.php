<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use SuperKernel\Mysql\Tests\Support\MysqlServer;
use Swoole\Coroutine;
use Throwable;

/** Covers that the connect timeout bounds only the setup of a connection to a real server. */
final class ConnectTimeoutTest extends CoroutineTestCase
{
    /** @throws Throwable When connecting or a statement fails */
    public function testTheDeadlineEndsOnceTheConnectionIsEstablished(): void
    {
        $config = MysqlServer::config();
        $pool = new MysqlPool();

        $this->runCoroutine(static function () use ($pool, $config): void {
            try {
                $database = $pool->get($config);

                self::assertSame(1, $database->scalar('SELECT 1'));

                $slept = Coroutine::sleep($config->connectTimeout + 0.5);

                self::assertTrue($slept, 'Nothing cancels the coroutine after its connection is established.');
                self::assertSame(2, $database->scalar('SELECT 2'));
            } finally {
                $pool->close();
            }
        });
    }
}
