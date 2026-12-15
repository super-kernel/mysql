<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Mapping;

use function str_replace;

/**
 * Quotes a table or column name for MySQL.
 *
 * @internal
 */
final class Identifier
{
    public static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
