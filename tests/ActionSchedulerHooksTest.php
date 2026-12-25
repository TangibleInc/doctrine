<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\ActionSchedulerHooks;
use Tangible\Doctrine\EntityManagerFactory;
use Tangible\Doctrine\Tests\Fixtures\Entity\TagEntity;
use Tangible\Doctrine\Tests\Stubs\WordPress;

/**
 * An action must not read what an earlier action in the same batch left in
 * the identity map. Pure in-memory: persist() of an entity with a generated
 * id writes nothing until a flush.
 */
final class ActionSchedulerHooksTest extends TestCase {
    protected function setUp(): void {
        WordPress::reset();
    }

    protected function tearDown(): void {
        EntityManagerFactory::reset();
        WordPress::reset();
    }

    private function seed(string $slug): \Doctrine\ORM\EntityManager {
        return EntityManagerFactory::getInstance([
            'plugin_slug' => $slug,
            'entity_paths' => [__DIR__.'/Fixtures/Entity'],
            'proxy_dir' => sys_get_temp_dir().'/tangible-doctrine-test-proxies',
            'table_prefix' => 'wp_',
            'server_version' => '8.0.36',
            'auto_create_database' => false,
        ]);
    }

    public function testEachActionStartsWithEveryPluginsIdentityMapEmpty(): void {
        $a = $this->seed('tngtest_a');
        $b = $this->seed('tngtest_b');
        $tagA = new TagEntity();
        $tagB = new TagEntity();
        $a->persist($tagA);
        $b->persist($tagB);

        ActionSchedulerHooks::register();
        $this->assertCount(1, WordPress::$actions['action_scheduler_before_execute']);
        WordPress::$actions['action_scheduler_before_execute'][0]();

        $this->assertFalse($a->contains($tagA));
        $this->assertFalse($b->contains($tagB));
    }
}
