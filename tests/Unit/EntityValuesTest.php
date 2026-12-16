<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionProperty;
use SuperKernel\Mysql\Exception\EntityMappingException;
use SuperKernel\Mysql\Mapping\EntityMetadata;
use SuperKernel\Mysql\Mapping\EntityMetadataRegistry;
use SuperKernel\Mysql\Mapping\EntityValues;
use SuperKernel\Mysql\Tests\Fixture\Entity\ArchivedNote;
use SuperKernel\Mysql\Tests\Fixture\Entity\Member;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Mysql\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Reflector\Reflector;

final class EntityValuesTest extends TestCase
{
    private const array FULL_ROW = [
        'id'        => 7,
        'name'      => 'Ada',
        'score'     => 9.5,
        'admin'     => 1,
        'joined_at' => '2026-12-01 10:00:00.250000',
        'status'    => 'blocked',
        'level'     => 2,
        'tags'      => '{"team": "core"}',
    ];

    public function testHydratesAnEntityFromARowWithoutItsConstructor(): void
    {
        $member = EntityValues::hydrate($this->member(), [
            'extra' => 'ignored',
        ] + self::FULL_ROW, new DateTimeZone('UTC'));

        self::assertInstanceOf(Member::class, $member);
        self::assertSame(7, $member->id);
        self::assertSame('Ada', $member->name);
        self::assertSame(9.5, $member->points);
        self::assertTrue($member->admin);
        self::assertSame('2026-12-01 10:00:00.250000', $member->joinedAt->format('Y-m-d H:i:s.u'));
        self::assertSame(MemberStatus::Blocked, $member->status);
        self::assertSame(MemberLevel::Premium, $member->level);
        self::assertSame([
            'team' => 'core',
        ], $member->tags);
        self::assertSame('kept', $member->unmapped);
    }

    /** @throws ReflectionException When the Member fixture lacks its joinedAt property */
    public function testLeavesPropertiesWhoseColumnTheRowLacks(): void
    {
        $member = EntityValues::hydrate($this->member(), [
            'id'   => 3,
            'name' => 'Grace',
        ], new DateTimeZone('UTC'));

        self::assertInstanceOf(Member::class, $member);
        self::assertSame('Grace', $member->name);
        self::assertNull($member->points);
        self::assertSame(MemberStatus::Active, $member->status);
        self::assertFalse(new ReflectionProperty(Member::class, 'joinedAt')->isInitialized($member));
    }

    public function testTellsWhetherARowHoldsEveryMappedColumn(): void
    {
        $metadata = $this->member();

        self::assertTrue(EntityValues::covers($metadata, self::FULL_ROW));
        self::assertFalse(EntityValues::covers($metadata, [
            'id'   => 3,
            'name' => 'Grace',
        ]));
    }

    public function testExtractsColumnValuesWithOrWithoutTheId(): void
    {
        $metadata = $this->member();
        $member = EntityValues::hydrate($metadata, [
            'id' => 7,
        ], new DateTimeZone('UTC'));
        self::assertInstanceOf(Member::class, $member);
        $member->name = 'Ada';
        $member->joinedAt = new DateTimeImmutable('2026-12-01 10:00:00');
        $member->tags = [
            'team' => 'core',
        ];
        $values = [
            'name'      => 'Ada',
            'score'     => null,
            'admin'     => false,
            'joined_at' => $member->joinedAt,
            'status'    => MemberStatus::Active,
            'level'     => MemberLevel::Basic,
            'tags'      => '{"team":"core"}',
        ];

        self::assertSame($values, EntityValues::extract($metadata, $member, false));
        self::assertSame([
            'id' => 7,
        ] + $values, EntityValues::extract($metadata, $member, true));
    }

    public function testExtractionNeedsEveryColumnInitialized(): void
    {
        $member = new Member();
        $member->name = 'Ada';

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(Member::class . '::$joinedAt must be initialized before its row is written.');

        EntityValues::extract($this->member(), $member, false);
    }

    public function testAnIdIsNullUntilItIsSet(): void
    {
        $metadata = $this->member();
        $notes = new EntityMetadataRegistry(new Reflector())->get(ArchivedNote::class);

        self::assertNull(EntityValues::identifier($metadata, new Member()));
        self::assertNull(EntityValues::identifier($notes, new ArchivedNote()));
        self::assertSame(7, EntityValues::identifier($metadata, EntityValues::hydrate($metadata, [
            'id' => 7,
        ], new DateTimeZone('UTC'))));
    }

    private function member(): EntityMetadata
    {
        return new EntityMetadataRegistry(new Reflector())->get(Member::class);
    }
}
