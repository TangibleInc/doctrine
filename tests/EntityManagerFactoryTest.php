<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\EntityManagerFactory;

/**
 * Registry semantics for multi-plugin EntityManager coexistence. Pure
 * in-memory: connections are lazy and auto_create_database is off, so no
 * database is touched.
 *
 * The regression under test: clearMetadataCache() used to call the global
 * reset(), so one plugin's version-bump migration evicted EVERY seeded
 * instance mid-boot. The migrating plugin then re-seeded only itself, and
 * getInstanceForPlugin()'s single-instance fallback served that survivor
 * to the other plugin — which queried the wrong table prefix and fataled
 * (wp_tangible_quiz_permission_entity, first boot after activation in CI).
 */
final class EntityManagerFactoryTest extends TestCase {
    protected function tearDown(): void {
        EntityManagerFactory::reset();
    }

    private function seed(string $slug): \Doctrine\ORM\EntityManager {
        return EntityManagerFactory::getInstance([
            'plugin_slug' => $slug,
            'entity_paths' => [__DIR__.'/Fixtures'],
            'proxy_dir' => sys_get_temp_dir().'/tangible-doctrine-test-proxies',
            'table_prefix' => 'wp_',
            'auto_create_database' => false,
        ]);
    }

    public function testClearMetadataCacheEvictsOnlyTheTargetPlugin(): void {
        $emA = $this->seed('plugin_a');
        $emB = $this->seed('plugin_b');

        EntityManagerFactory::clearMetadataCache(['plugin_slug' => 'plugin_b']);

        $this->assertSame(
            $emA,
            EntityManagerFactory::getInstanceForPlugin('plugin_a'),
            'The non-migrating plugin must keep its seeded EntityManager',
        );

        $this->assertNotSame(
            $emB,
            $this->seed('plugin_b'),
            'The migrating plugin must get a fresh EntityManager on re-seed',
        );
    }

    public function testEvictedPluginResolvesItsOwnInstanceAfterReseeding(): void {
        $this->seed('plugin_a');
        $this->seed('plugin_b');

        EntityManagerFactory::clearMetadataCache(['plugin_slug' => 'plugin_b']);
        $reseeded = $this->seed('plugin_b');

        $this->assertSame($reseeded, EntityManagerFactory::getInstanceForPlugin('plugin_b'));
    }

    public function testEvictingTheDefaultPromotesAnotherSeededInstance(): void {
        $this->seed('plugin_a');
        $emB = $this->seed('plugin_b');

        EntityManagerFactory::resetForPlugin('plugin_a');

        $this->assertSame(
            $emB,
            EntityManagerFactory::getInstance(),
            'No-arg getInstance() must not manufacture a phantom instance under the stale default slug',
        );
    }

    public function testResetForPluginOnEmptyRegistryIsANoOp(): void {
        EntityManagerFactory::resetForPlugin('never_seeded');

        $this->assertTrue(true);
    }

    /**
     * Doctrine closes an EntityManager for good when a flush fails or a
     * wrapped transaction throws, and every repository of the plugin shares
     * it, so one refused write used to cost every write after it in the same
     * PHP process: the rest of an outbox batch.
     */
    public function testAClosedEntityManagerIsReplacedOnTheSameConnection(): void {
        $closed = $this->seed('tngtest_a');
        $closed->close();

        $reopened = EntityManagerFactory::reopenIfClosed('tngtest_a');

        $this->assertTrue($reopened->isOpen());
        $this->assertNotSame($closed, $reopened);
        $this->assertSame($closed->getConnection(), $reopened->getConnection(), 'no new database connection');
        $this->assertSame($closed->getConfiguration(), $reopened->getConfiguration());
        $this->assertSame($reopened, EntityManagerFactory::getInstanceForPlugin('tngtest_a'), 'repositories resolve the new one');
    }

    /**
     * A failed flush inside a transaction rolls back to its savepoint instead
     * of dooming the whole transaction.
     */
    public function testConnectionsNestTransactionsWithSavepoints(): void {
        $this->assertTrue($this->seed('tngtest_a')->getConnection()->getNestTransactionsWithSavepoints());
    }

    public function testAnOpenEntityManagerIsLeftAlone(): void {
        $open = $this->seed('tngtest_a');

        $this->assertSame($open, EntityManagerFactory::reopenIfClosed('tngtest_a'));
    }

    public function testReopeningOnePluginLeavesTheOthersAlone(): void {
        $a = $this->seed('tngtest_a');
        $b = $this->seed('tngtest_b');
        $a->close();

        EntityManagerFactory::reopenIfClosed('tngtest_a');

        $this->assertSame($b, EntityManagerFactory::getInstanceForPlugin('tngtest_b'));
    }

    public function testWithoutASlugTheDefaultInstanceIsReopened(): void {
        $default = $this->seed('tngtest_a');
        $default->close();

        $this->assertTrue(EntityManagerFactory::reopenIfClosed()->isOpen());
        $this->assertTrue(EntityManagerFactory::getInstance()->isOpen());
    }

    /**
     * Which plugin seeds first depends on load order, so with two seeded a
     * slug-less call would hand one plugin the other's tables.
     */
    public function testWithoutASlugTwoSeededInstancesAreAmbiguous(): void {
        $this->seed('tngtest_a');
        $this->seed('tngtest_b');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous EntityManager: getInstance() was called without a plugin_slug while 2 plugins have seeded one.');

        EntityManagerFactory::getInstance();
    }

    public function testWithASlugTwoSeededInstancesStillResolve(): void {
        $this->seed('tngtest_a');
        $b = $this->seed('tngtest_b');

        $this->assertSame($b, EntityManagerFactory::getInstance(['plugin_slug' => 'tngtest_b']));
    }
}
