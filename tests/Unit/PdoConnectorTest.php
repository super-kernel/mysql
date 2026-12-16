<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use RuntimeException;
use SuperKernel\Mysql\Connection\PdoConnector;
use SuperKernel\Mysql\Exception\MysqlConnectionException;
use SuperKernel\Mysql\Tests\Fixture\MysqlOptions;
use SuperKernel\Mysql\Tests\Support\CoroutineTestCase;
use Swoole\Coroutine;
use Throwable;

use function fclose;
use function is_resource;
use function microtime;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrchr;
use function substr;

final class PdoConnectorTest extends CoroutineTestCase
{
    /** @throws Throwable When the coroutine fails otherwise */
    public function testGivesUpWhenTheServerDoesNotAnswerWithinTheConnectTimeout(): void
    {
        $this->runCoroutine(static function (): void {
            // Like a hung server or a proxy without a backend, it accepts the connection and never answers.
            $server = stream_socket_server('tcp://127.0.0.1:0')
                ?: throw new RuntimeException('The silent server cannot listen.');
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
            $accepted = null;
            Coroutine::create(static function () use ($server, &$accepted): void {
                $accepted = stream_socket_accept($server, 5);
            });
            $start = microtime(true);

            try {
                PdoConnector::connect(MysqlOptions::create(port: $port));
                self::fail('Connecting to a server that does not answer must give up.');
            } catch (MysqlConnectionException $exception) {
                self::assertSame(
                    'Connecting to MySQL took longer than its connect timeout of 1 s.',
                    $exception->getMessage(),
                );
                self::assertLessThan(2.0, microtime(true) - $start);
            } finally {
                if (is_resource($accepted)) {
                    fclose($accepted);
                }

                fclose($server);
            }
        });
    }
}
