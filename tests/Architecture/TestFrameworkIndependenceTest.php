<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function dirname;
use function file_get_contents;
use function in_array;
use function is_array;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function token_get_all;

use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_STRING;

/** Keeps the package, RollbackScope included, free of PHPUnit, which only its own tests use. */
final class TestFrameworkIndependenceTest extends TestCase
{
    public function testSourceNamesNoPhpUnitDeclaration(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS),
        );
        $names = [];

        foreach ($iterator as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            $this->assertNotFalse($contents, sprintf('Unable to read %s.', $file->getPathname()));

            foreach (token_get_all($contents) as $token) {
                if (!is_array($token) || !in_array($token[0], [
                    T_NAME_FULLY_QUALIFIED,
                    T_NAME_QUALIFIED,
                    T_STRING,
                ], true)) {
                    continue;
                }

                $name = strtolower(ltrim($token[1], '\\'));

                if ('phpunit' === $name || str_starts_with($name, 'phpunit\\')) {
                    $names[] = sprintf('%s:%d %s', $file->getFilename(), $token[2], $token[1]);
                }
            }
        }

        self::assertSame([], $names);
    }
}
