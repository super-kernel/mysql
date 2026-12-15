<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Exception;

use InvalidArgumentException;
use Psr\Container\ContainerExceptionInterface;

final class InvalidMysqlConfigurationException extends InvalidArgumentException implements
    MysqlExceptionInterface,
    ContainerExceptionInterface
{
}
