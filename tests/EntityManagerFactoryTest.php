<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Tangible\Doctrine\EntityManagerFactory;
use Tangible\Doctrine\MetadataCachePool;
use Tangible\Doctrine\Tests\Fixtures\Entity\TagEntity;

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
            'server_version' => '8.0.36',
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
        $this->expectExceptionMessage('Ambiguous EntityManager: getInstance() was called without a plugin_slug while 2 plugins have registered one.');

        EntityManagerFactory::getInstance();
    }

    public function testWithASlugTwoSeededInstancesStillResolve(): void {
        $this->seed('tngtest_a');
        $b = $this->seed('tngtest_b');

        $this->assertSame($b, EntityManagerFactory::getInstance(['plugin_slug' => 'tngtest_b']));
    }

    public function testRegisteringAConfigBuildsNothing(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));

        $this->assertSame([], (new \ReflectionClass(EntityManagerFactory::class))->getStaticPropertyValue('instances'));
    }

    public function testARegisteredPluginsEntityManagerIsBuiltFromItsConfigOnFirstUse(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));

        $em = EntityManagerFactory::getInstanceForPlugin('tngtest_a');

        $this->assertSame('wp_tngtest_a_tag_entity', $em->getConfiguration()->getNamingStrategy()->classToTableName(TagEntity::class));
        $this->assertSame($em, EntityManagerFactory::getInstanceForPlugin('tngtest_a'), 'built once');
    }

    /** The migration hooks pass a narrower config than the plugin registered. */
    public function testAConfigPassedLaterFillsInFromTheRegisteredOne(): void {
        EntityManagerFactory::registerConfig(array_merge($this->config('tngtest_a'), ['proxy_dir' => sys_get_temp_dir().'/tngtest-registered-proxies']));

        $em = EntityManagerFactory::getInstance(['plugin_slug' => 'tngtest_a', 'table_prefix' => 'wp_2_']);

        $this->assertSame(sys_get_temp_dir().'/tngtest-registered-proxies', $em->getConfiguration()->getProxyDir());
        $this->assertSame('wp_2_tngtest_a_tag_entity', $em->getConfiguration()->getNamingStrategy()->classToTableName(TagEntity::class));
    }

    public function testWithoutASlugTwoRegisteredPluginsAreAmbiguousBeforeEitherIsBuilt(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));
        EntityManagerFactory::registerConfig($this->config('tngtest_b'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('while 2 plugins have registered one');

        EntityManagerFactory::getInstance();
    }

    public function testAnUnknownSlugIsRefusedWhileTwoPluginsAreRegistered(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));
        EntityManagerFactory::registerConfig($this->config('tngtest_b'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No EntityManager registered for plugin "tngtest_c" while 2 are; refusing to guess.');

        EntityManagerFactory::getInstanceForPlugin('tngtest_c');
    }

    public function testWithOnePluginRegisteredTheSlugLessCallBuildsThatPlugin(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));

        $this->assertSame(EntityManagerFactory::getInstanceForPlugin('tngtest_a'), EntityManagerFactory::getInstance());
    }

    public function testAnEvictedPluginIsRebuiltFromItsRegisteredConfig(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));
        $evicted = EntityManagerFactory::getInstanceForPlugin('tngtest_a');

        EntityManagerFactory::resetForPlugin('tngtest_a');
        $rebuilt = EntityManagerFactory::getInstanceForPlugin('tngtest_a');

        $this->assertNotSame($evicted, $rebuilt);
        $this->assertSame('wp_tngtest_a_tag_entity', $rebuilt->getConfiguration()->getNamingStrategy()->classToTableName(TagEntity::class));
        $this->assertSame($rebuilt, EntityManagerFactory::getInstance(), 'still the default');
    }

    public function testAConfigWithoutASlugCannotBeRegistered(): void {
        $this->expectException(\InvalidArgumentException::class);

        EntityManagerFactory::registerConfig(['table_prefix' => 'wp_']);
    }

    public function testResetForgetsRegisteredConfigs(): void {
        EntityManagerFactory::registerConfig($this->config('tngtest_a'));
        EntityManagerFactory::registerConfig($this->config('tngtest_b'));

        EntityManagerFactory::reset();
        EntityManagerFactory::registerConfig($this->config('tngtest_c'));

        $this->assertSame(EntityManagerFactory::getInstanceForPlugin('tngtest_c'), EntityManagerFactory::getInstance(), 'one plugin known, no ambiguity');
    }

    /**
     * Metadata holds the full table name, site prefix included. Two sites on
     * one Redis (or the subsites of a multisite) once shared a namespace, so
     * the second site read the first one's table names.
     */
    public function testSitesSharingACacheServerEachGetTheirOwnTableNames(): void {
        $server = new ArrayAdapter();
        MetadataCachePool::useBackends([
            'Redis' => static fn (string $namespace, int $lifetime): CacheItemPoolInterface => new ProxyAdapter($server, $namespace, $lifetime),
        ]);

        try {
            $site = fn (string $prefix): \Doctrine\ORM\EntityManager => EntityManagerFactory::create(array_merge($this->config('tngtest_a'), [
                'table_prefix' => $prefix,
                'cache_version' => '1.0.0',
                'dev_mode' => false,
                'server_version' => '8.0.36',
            ]));

            $this->assertSame('wp_tngtest_a_tag_entity', $site('wp_')->getClassMetadata(TagEntity::class)->getTableName());
            $this->assertNotSame([], $server->getValues(), 'the first site cached its metadata on the shared server');

            $this->assertSame('wp_2_tngtest_a_tag_entity', $site('wp_2_')->getClassMetadata(TagEntity::class)->getTableName());
            $this->assertSame('wp_tngtest_a_tag_entity', $site('wp_')->getClassMetadata(TagEntity::class)->getTableName(), 'read back from the cache');
        } finally {
            MetadataCachePool::useBackends(null);
        }
    }

    /** @return array<string, mixed> */
    private function config(string $slug): array {
        return [
            'plugin_slug' => $slug,
            'entity_paths' => [__DIR__.'/Fixtures'],
            'proxy_dir' => sys_get_temp_dir().'/tangible-doctrine-test-proxies',
            'table_prefix' => 'wp_',
            'auto_create_database' => false,
        ];
    }
}
