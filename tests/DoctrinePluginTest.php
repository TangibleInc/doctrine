<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use Doctrine\Deprecations\Deprecation;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\DoctrinePlugin;
use Tangible\Doctrine\EntityManagerFactory;
use Tangible\Doctrine\IDoctrineAware;
use Tangible\Doctrine\Tests\Stubs\FakeWpdb;
use Tangible\Doctrine\UsesDoctrine;

/**
 * A plugin's Doctrine identity, stated once (#551).
 *
 * The factory took config from several places (the registry, getInstance()'s
 * argument, the migration hooks' parameters) and the last one won, and it
 * handed a call without a slug whichever plugin registered first. Each worked
 * with one plugin and went wrong with several. DoctrinePlugin holds a
 * plugin's identity (slug, entity paths, proxy dir, excluded tables) and
 * every context reaches the database through it; contexts differ only in
 * how they connect.
 */
final class DoctrinePluginTest extends TestCase {
    private const IDENTITY_FILE = __DIR__.'/Fixtures/doctrine.php';

    protected function setUp(): void {
        $GLOBALS['wpdb'] = new FakeWpdb();
        Deprecation::enableTrackingDeprecations();
    }

    protected function tearDown(): void {
        EntityManagerFactory::reset();
        unset($GLOBALS['wpdb']);
        Deprecation::disable();
    }

    /** @return array<string, mixed> */
    private static function identity(array $overrides = []): array {
        return array_merge(require self::IDENTITY_FILE, $overrides);
    }

    public function testRegisteringTheSameIdentityAgainReturnsTheSamePlugin(): void {
        $first = DoctrinePlugin::register(self::identity(), '1.0.0');

        self::assertSame($first, DoctrinePlugin::register(self::identity(), '1.0.0'));
        self::assertSame($first, DoctrinePlugin::get('tngtest'));
        self::assertSame('tngtest', $first->slug());
    }

    public function testRegisteringADifferentIdentityUnderTheSameSlugFails(): void {
        DoctrinePlugin::register(self::identity(), '1.0.0');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"tngtest"');

        DoctrinePlugin::register(self::identity(['excluded_tables' => []]), '1.0.0');
    }

    public function testAnUnregisteredSlugFailsNamingIt(): void {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"tngtest_missing"');

        DoctrinePlugin::get('tngtest_missing');
    }

    public function testTheIdentityNeedsASlugAndEntityPaths(): void {
        $identity = self::identity();
        unset($identity['entity_paths']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('entity_paths');

        DoctrinePlugin::register($identity, '1.0.0');
    }

    /** How to reach the database belongs to a context, never to the identity. */
    public function testTheIdentityRejectsConnectionSettings(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('dev_connection');

        DoctrinePlugin::register(self::identity(['dev_connection' => ['host' => 'db']]), '1.0.0');
    }

    /** What the plugin is cannot be changed per context. */
    public function testAContextRejectsIdentitySettings(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('excluded_tables');

        DoctrinePlugin::fromFile(self::IDENTITY_FILE)->withContext(['excluded_tables' => []]);
    }

    public function testAPluginFromTheFileIsNotRegistered(): void {
        $plugin = DoctrinePlugin::fromFile(self::IDENTITY_FILE);

        self::assertSame('tngtest', $plugin->slug());

        $this->expectException(\LogicException::class);
        DoctrinePlugin::get('tngtest');
    }

    public function testAContextKeepsTheIdentityAndLeavesTheOriginalAlone(): void {
        $plugin = DoctrinePlugin::fromFile(self::IDENTITY_FILE);

        $test = $plugin->withContext(['table_prefix' => 'test_']);

        self::assertNotSame($plugin, $test);
        self::assertSame('tngtest', $test->slug());
        self::assertSame('test_tngtest_', $this->tablePrefixOf($test->entityManager()));
    }

    /** The site's prefix is read when the EntityManager is built, not when the plugin registers. */
    public function testTheTablePrefixComesFromWordPressWhenTheEntityManagerIsBuilt(): void {
        $plugin = DoctrinePlugin::register(self::identity(), '1.0.0');
        $GLOBALS['wpdb']->prefix = 'wp_2_';

        self::assertSame('wp_2_tngtest_', $this->tablePrefixOf($plugin->entityManager()));
    }

    public function testTheExcludedTablesAreHiddenFromTheEntityManager(): void {
        $filter = DoctrinePlugin::register(self::identity(), '1.0.0')
            ->entityManager()->getConnection()->getConfiguration()->getSchemaAssetsFilter();

        self::assertFalse($filter('wp_tngtest_ddd_outbox'));
        self::assertTrue($filter('wp_tngtest_tag_entity'));
    }

    public function testTheRegisteredPluginsEntityManagerIsTheFactorysForItsSlug(): void {
        $plugin = DoctrinePlugin::register(self::identity(), '1.0.0');

        self::assertSame($plugin->entityManager(), EntityManagerFactory::getInstanceForPlugin('tngtest'));
    }

    /** A closed or evicted EntityManager is replaced; the plugin hands out the replacement. */
    public function testThePluginFollowsTheEntityManagerThatReplacesAClosedOne(): void {
        $plugin = DoctrinePlugin::register(self::identity(), '1.0.0');
        $closed = $plugin->entityManager();
        $closed->close();

        $plugin->reopenIfClosed();

        self::assertNotSame($closed, $plugin->entityManager());
        self::assertTrue($plugin->entityManager()->isOpen());
    }

    public function testThePluginFollowsAnEvictedEntityManager(): void {
        $plugin = DoctrinePlugin::register(self::identity(), '1.0.0');
        $evicted = $plugin->entityManager();

        $plugin->reset();

        self::assertNotSame($evicted, $plugin->entityManager());
    }

    public function testTheVersionKeysTheCache(): void {
        $plugin = DoctrinePlugin::register(self::identity(), '1.2.3');

        self::assertSame('1.2.3', $plugin->config()['cache_version'] ?? null);
    }

    /**
     * The factory auto-creates the database in dev mode, which WP_DEBUG and
     * WP-CLI turn on: a second connection and SHOW DATABASES on every build,
     * on a site whose database WordPress already has. The tests run in the
     * CLI, so dev mode is on here too.
     */
    public function testARegisteredPluginNeverCreatesTheDatabase(): void {
        $plugin = DoctrinePlugin::register(self::identity(), '1.0.0');

        self::assertFalse($plugin->config()['auto_create_database'] ?? null);
    }

    public function testAToolCanStillAskForTheDatabaseToBeCreated(): void {
        $tool = DoctrinePlugin::fromFile(self::IDENTITY_FILE)->withContext(['auto_create_database' => true]);

        self::assertTrue($tool->config()['auto_create_database'] ?? null);
    }

    public function testAWiredRepositoryUsesItsPlugin(): void {
        DoctrinePlugin::register(self::identity(), '1.0.0');
        $other = DoctrinePlugin::register(self::identity(['plugin_slug' => 'tngtest_b']), '1.0.0');
        $repository = new DoctrineAwareRepository();

        $repository->set_doctrine($other);

        self::assertSame($other->entityManager(), $repository->get_entity_manager());
    }

    /**
     * Tests construct repositories without the container; the test base names
     * the plugin they default to. With two plugins registered, a slugless
     * call would otherwise be ambiguous.
     */
    public function testAnUnwiredRepositoryUsesTheExplicitDefault(): void {
        DoctrinePlugin::register(self::identity(), '1.0.0');
        $default = DoctrinePlugin::register(self::identity(['plugin_slug' => 'tngtest_b']), '1.0.0');

        DoctrinePlugin::useAsDefault($default);

        self::assertSame($default->entityManager(), (new DoctrineAwareRepository())->get_entity_manager());
    }

    public function testResettingTheFactoryForgetsTheDefaultAndTheRegistrations(): void {
        DoctrinePlugin::useAsDefault(DoctrinePlugin::register(self::identity(), '1.0.0'));

        EntityManagerFactory::reset();

        $this->expectException(\LogicException::class);
        DoctrinePlugin::get('tngtest');
    }

    /** @return iterable<string, array{\Closure(): void, string}> */
    public static function deprecatedCalls(): iterable {
        yield 'getInstance() without a slug' => [
            static function (): void {
                EntityManagerFactory::registerConfig(self::identity());
                EntityManagerFactory::getInstance();
            },
            'getInstance-without-slug',
        ];
        yield 'getInstance() with a config' => [
            static fn () => EntityManagerFactory::getInstance(self::identity()),
            'getInstance-config',
        ];
        yield 'registerConfig()' => [
            static fn () => EntityManagerFactory::registerConfig(self::identity()),
            'registerConfig',
        ];
        yield 'set_doctrine_plugin_slug()' => [
            static fn () => (new DoctrineAwareRepository())->set_doctrine_plugin_slug('tngtest'),
            'set_doctrine_plugin_slug',
        ];
    }

    /**
     * @dataProvider deprecatedCalls
     *
     * @param \Closure(): void $call
     */
    public function testTheOldWaysStillWorkAndReportTheirDeprecation(\Closure $call, string $anchor): void {
        $call();

        $reported = array_filter(
            Deprecation::getTriggeredDeprecations(),
            static fn (int $count, string $link): bool => str_ends_with($link, '#'.$anchor),
            \ARRAY_FILTER_USE_BOTH,
        );
        self::assertSame([1], array_values($reported), 'reported once, under its own anchor');
    }

    private function tablePrefixOf(EntityManager $em): string {
        return $em->getConfiguration()->getNamingStrategy()->getTablePrefix();
    }
}

/** @internal */
final class DoctrineAwareRepository implements IDoctrineAware {
    use UsesDoctrine;
}
