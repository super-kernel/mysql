<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Attribute\Column;
use SuperKernel\Mysql\Attribute\Id;
use SuperKernel\Mysql\Attribute\Table;

final class AttributeTest extends TestCase
{
    /** @return iterable<string, array{Closure(): object, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'empty table' => [
            static fn(): Table => new Table(''),
            'Table name must be non-empty and contain no NUL bytes.',
        ];
        yield 'table with a NUL byte' => [
            static fn(): Table => new Table("members\0"),
            'Table name must be non-empty and contain no NUL bytes.',
        ];
        yield 'empty connection' => [
            static fn(): Table => new Table('members', ''),
            'Table connection must be non-empty and contain no NUL bytes when provided.',
        ];
        yield 'empty column' => [
            static fn(): Column => new Column(''),
            'Column name must be non-empty and contain no NUL bytes when provided.',
        ];
    }

    /** @param Closure(): object $create */
    #[DataProvider('invalidArguments')]
    public function testRejectsAnInvalidArgument(Closure $create, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $create();
    }

    public function testKeepsTheirArguments(): void
    {
        $table = new Table('archived_notes', 'archive');

        self::assertSame('archived_notes', $table->name);
        self::assertSame('archive', $table->connection);
        self::assertNull(new Table('members')->connection);
        self::assertNull(new Column()->name);
        self::assertSame('joined_at', new Column('joined_at')->name);
        self::assertTrue(new Id()->generated);
        self::assertFalse(new Id(generated: false)->generated);
    }
}
