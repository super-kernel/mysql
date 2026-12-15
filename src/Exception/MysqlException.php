<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Exception;

use RuntimeException;

class MysqlException extends RuntimeException implements MysqlExceptionInterface
{
}
