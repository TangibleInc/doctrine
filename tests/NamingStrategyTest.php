<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\NamingStrategy;
use Tangible\Doctrine\Tests\Fixtures\Entity\ItemEntity;
use Tangible\Doctrine\Tests\Fixtures\Entity\TagEntity;

/**
 * Derived names carry the prefix exactly once, on the table, never on a
 * column. The join table of an unnamed many-to-many used to come out as
 * `wp_tngtest_wp_tngtest_tag_entity_wp_tngtest_item_entity` because the
 * parent's joinTableName() composes the already-prefixed classToTableName().
 */
final class NamingStrategyTest extends TestCase {
    private NamingStrategy $strategy;

    protected function setUp(): void {
        $this->strategy = new NamingStrategy('wp_tngtest_');
    }

    public function testEntityTableIsPrefixedOnce(): void {
        self::assertSame('wp_tngtest_tag_entity', $this->strategy->classToTableName(TagEntity::class));
    }

    public function testJoinTableIsPrefixedOnce(): void {
        self::assertSame(
            'wp_tngtest_tag_entity_item_entity',
            $this->strategy->joinTableName(TagEntity::class, ItemEntity::class, 'items'),
        );
    }

    public function testJoinKeyColumnCarriesNoPrefix(): void {
        self::assertSame('tag_entity_id', $this->strategy->joinKeyColumnName(TagEntity::class, null));
        self::assertSame('item_entity_uuid', $this->strategy->joinKeyColumnName(ItemEntity::class, 'uuid'));
    }
}
