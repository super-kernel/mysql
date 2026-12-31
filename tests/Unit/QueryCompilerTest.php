<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use LogicException;
use PHPUnit\Framework\TestCase;
use SuperKernel\Mysql\Query\Clause\QueryParts;
use SuperKernel\Mysql\Query\Compiler\AggregateCompiler;
use SuperKernel\Mysql\Query\Compiler\InsertCompiler;
use SuperKernel\Mysql\Query\Compiler\WriteCompiler;
use SuperKernel\Mysql\Query\Expression;
use SuperKernel\Mysql\Query\Page;

/** Covers the writes and aggregates that the query builder runs, whose SQL toSql() does not show. */
final class QueryCompilerTest extends TestCase
{
    public function testInsertsRowsWithTheirColumnsInTheFirstRowsOrder(): void
    {
        self::assertStatement(
            'INSERT INTO `tickets` (`title`, `opened_at`) VALUES (?, NOW()), (?, ?)',
            [
                'first',
                'second',
                '2026-12-30 10:00:00',
            ],
            InsertCompiler::insert(self::table(), [
                [
                    'title'     => 'first',
                    'opened_at' => Expression::raw('NOW()'),
                ],
                [
                    'opened_at' => '2026-12-30 10:00:00',
                    'title'     => 'second',
                ],
            ], false),
        );
        self::assertStatement(
            'INSERT IGNORE INTO `tickets` (`title`) VALUES (?)',
            [
                'only',
            ],
            InsertCompiler::insert(self::table(), [
                'title' => 'only',
            ], true),
        );
        self::assertStatement(
            'INSERT INTO `tickets` (`title`) SELECT `title` FROM `drafts` WHERE `ready` = ?',
            [
                true,
            ],
            InsertCompiler::using(self::table(), [
                'title',
            ], Expression::raw('SELECT `title` FROM `drafts` WHERE `ready` = ?', [
                true,
            ])),
        );
    }

    public function testUpsertsWithTheInsertedRowAndItsColumnsAsAliases(): void
    {
        self::assertStatement(
            'INSERT INTO `tickets` (`code`, `title`) VALUES (?, ?) AS `superkernel_row` (`new_code`, `new_title`)'
            . ' ON DUPLICATE KEY UPDATE `code` = `superkernel_row`.`new_code`, `title` = `superkernel_row`.`new_title`',
            [
                'A1',
                'first',
            ],
            InsertCompiler::upsert(self::table(), [
                'code'  => 'A1',
                'title' => 'first',
            ], null),
        );
        self::assertStatement(
            'INSERT INTO `tickets` (`code`, `title`) VALUES (?, ?), (?, ?)'
            . ' AS `superkernel_row` (`new_code`, `new_title`) ON DUPLICATE KEY UPDATE'
            . ' `title` = `superkernel_row`.`new_title`, `edits` = edits + 1, `state` = ?',
            [
                'A1',
                'first',
                'B2',
                'second',
                'open',
            ],
            InsertCompiler::upsert(self::table(), [
                [
                    'code'  => 'A1',
                    'title' => 'first',
                ],
                [
                    'code'  => 'B2',
                    'title' => 'second',
                ],
            ], [
                'title',
                'edits' => Expression::raw('edits + 1'),
                'state' => 'open',
            ]),
        );
    }

    public function testUpdatesAndDeletesTheSelectedRows(): void
    {
        $parts = self::table()
            ->withFrom(new Expression('`tickets` AS `t`'), '`tickets`', '`t`')
            ->withJoin(new Expression('INNER JOIN `owners` ON `owners`.`id` = `t`.`owner_id`'))
            ->withWhere('AND', new Expression('`owners`.`active` = ?', [
                false,
            ]));

        self::assertStatement(
            'UPDATE `tickets` AS `t` INNER JOIN `owners` ON `owners`.`id` = `t`.`owner_id` SET `t`.`state` = ?'
            . ' WHERE `owners`.`active` = ?',
            [
                'orphaned',
                false,
            ],
            WriteCompiler::update($parts, new Expression('`t`.`state` = ?', [
                'orphaned',
            ])),
        );
        self::assertStatement(
            'DELETE `t` FROM `tickets` AS `t` INNER JOIN `owners` ON `owners`.`id` = `t`.`owner_id`'
            . ' WHERE `owners`.`active` = ?',
            [
                false,
            ],
            WriteCompiler::delete($parts),
        );
        self::assertStatement(
            'DELETE FROM `tickets` ORDER BY `id` LIMIT ?',
            [
                100,
            ],
            WriteCompiler::delete(
                self::table()->withUnconditioned()->withOrder(new Expression('`id`'))->withLimit(100),
            ),
        );
    }

    public function testCountsDirectlyOrOverADerivedTable(): void
    {
        $parts = self::table()->withWhere('AND', new Expression('`state` = ?', [
            'open',
        ]))->withOrder(new Expression('`id` DESC'));

        self::assertStatement(
            'SELECT COUNT(*) FROM `tickets` WHERE `state` = ?',
            [
                'open',
            ],
            AggregateCompiler::count($parts),
        );
        self::assertStatement(
            'SELECT COUNT(*) FROM (SELECT `owner_id` FROM `tickets` WHERE `state` = ? GROUP BY `owner_id`) AS'
            . ' `superkernel_count`',
            [
                'open',
            ],
            AggregateCompiler::count($parts->withColumns([
                new Expression('`owner_id`'),
            ])->withGroups([
                new Expression('`owner_id`'),
            ])),
        );
        self::assertStatement(
            'SELECT COUNT(*) FROM (SELECT * FROM `tickets` WHERE `state` = ? ORDER BY `id` DESC LIMIT ?) AS'
            . ' `superkernel_count`',
            [
                'open',
                3,
            ],
            AggregateCompiler::count($parts->withLimit(3)),
        );
        self::assertStatement(
            'SELECT SUM(`total`) FROM `tickets` WHERE `state` = ?',
            [
                'open',
            ],
            AggregateCompiler::aggregate($parts, 'SUM', 'total'),
        );
        self::assertStatement(
            'SELECT EXISTS(SELECT * FROM `tickets` WHERE `state` = ? ORDER BY `id` DESC)',
            [
                'open',
            ],
            AggregateCompiler::exists($parts),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'max() needs a query without distinct(), groupBy(), having(), union(), limit(), and offset(); aggregate a'
            . ' fromSub() query instead.',
        );

        AggregateCompiler::aggregate($parts->withLimit(1), 'MAX', 'total');
    }

    public function testCountsThePagesOfRows(): void
    {
        self::assertSame(1, new Page([], 0, 10, 1)->lastPage());
        self::assertSame(1, new Page([], 10, 10, 1)->lastPage());
        self::assertSame(2, new Page([], 11, 10, 2)->lastPage());

        $this->expectExceptionMessageIs(
            'A page needs a total of at least 0, and a page size and number of at least 1.',
        );

        new Page([], 1, 0, 1);
    }

    /** @param list<mixed> $bindings */
    private static function assertStatement(string $sql, array $bindings, Expression $statement): void
    {
        self::assertSame($sql, $statement->sql);
        self::assertSame($bindings, $statement->bindings);
    }

    private static function table(): QueryParts
    {
        return new QueryParts()->withFrom(new Expression('`tickets`'), '`tickets`', '`tickets`');
    }
}
