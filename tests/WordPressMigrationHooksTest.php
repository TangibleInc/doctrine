<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\DoctrinePlugin;
use Tangible\Doctrine\EntityManagerFactory;
use Tangible\Doctrine\Tests\Stubs\FakeWpdb;
use Tangible\Doctrine\Tests\Stubs\WordPress;

use function Tangible\Doctrine\register_migration_hooks;

/**
 * The `{slug}_should_run_migrations` filter: a plugin whose schema is optional
 * on a site (MemberSync on a memberships-only site) returns false from it, and
 * the hooks must then do nothing at all — no EntityManager, no table, no
 * version stamp — on activation and on version bump alike. The positive path
 * runs the fixture migration against a live MySQL, like MigrationRunnerTest,
 * and skips when none is reachable.
 */
final class WordPressMigrationHooksTest extends TestCase {
    private const PLUGIN_SLUG = 'tngtest';
    private const VERSION = '9.9.9';

    private FakeWpdb $wpdb;

    protected function setUp(): void {
        WordPress::reset();
        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void {
        $this->dropFixtureTables();
        EntityManagerFactory::reset();
        unset($GLOBALS['wpdb']);
        WordPress::reset();
    }

    public function testHeldBackSiteRunsNothingOnActivation(): void {
        WordPress::$filters[self::PLUGIN_SLUG.'_should_run_migrations'] = static fn (): bool => false;
        $this->registerHooks();

        $result = (WordPress::$activationHooks[__FILE__])();

        self::assertSame(['success' => false, 'migrations_executed' => 0, 'skipped' => true], $result);
        self::assertArrayNotHasKey(self::PLUGIN_SLUG.'_version', WordPress::$options, 'the version stays unstored so the run happens once the filter allows it');
        self::assertArrayNotHasKey(self::PLUGIN_SLUG, $this->seededInstances(), 'no EntityManager is built for a held-back plugin');
    }

    public function testHeldBackSiteRunsNothingOnVersionBump(): void {
        WordPress::$filters[self::PLUGIN_SLUG.'_should_run_migrations'] = static fn (): bool => false;
        $this->registerHooks();

        foreach (WordPress::$actions['plugins_loaded'] as $callback) {
            $callback();
        }

        self::assertArrayNotHasKey(self::PLUGIN_SLUG.'_version', WordPress::$options);
        self::assertArrayNotHasKey(self::PLUGIN_SLUG, $this->seededInstances());
    }

    /**
     * On the activation request plugins_loaded has already fired before the
     * plugin file loads, so a registration hooked onto it never runs there.
     * The plugin registers its identity and its hooks in one call, and the
     * activation run uses that identity, excluded tables included: hooks that
     * passed their own (empty) list once won over the registered one (#551).
     */
    public function testTheActivationRunUsesTheRegisteredIdentity(): void {
        $this->requireDatabase();
        $plugin = DoctrinePlugin::register(require __DIR__.'/Fixtures/doctrine.php', self::VERSION);
        $plugin->registerMigrationHooks(__FILE__, __DIR__.'/Fixtures/migrations.php');

        $result = (WordPress::$activationHooks[__FILE__])();

        self::assertTrue($result['success']);
        self::assertSame(self::VERSION, WordPress::$options[self::PLUGIN_SLUG.'_version'] ?? null);
        $filter = EntityManagerFactory::getInstanceForPlugin(self::PLUGIN_SLUG)
            ->getConnection()->getConfiguration()->getSchemaAssetsFilter();
        self::assertFalse($filter('wp_tngtest_ddd_outbox'), "the run kept the identity's excluded tables");
        self::assertSame($plugin->entityManager(), EntityManagerFactory::getInstanceForPlugin(self::PLUGIN_SLUG), "the run used the plugin's own EntityManager");
    }

    public function testVersionBumpRunsMigrationsAndStoresTheVersionByDefault(): void {
        $this->requireDatabase();
        $this->registerHooks();

        foreach (WordPress::$actions['plugins_loaded'] as $callback) {
            $callback();
        }

        self::assertSame(self::VERSION, WordPress::$options[self::PLUGIN_SLUG.'_version'] ?? null, 'the version is stamped once the run succeeds');
        self::assertTrue($this->tableExists('wp_tngtest_replay_a'), 'the fixture migration ran under the full prefix');
        self::assertTrue($this->wpdb->took_the_lock(), 'the run holds the upgrade lock');
        self::assertTrue($this->wpdb->released_the_lock(), 'and releases it afterwards');
    }

    /**
     * Every request that sees the old version used to run the upgrade at
     * once: their dbDelta calls and migrations raced, and all but the first
     * failed ("Duplicate column name"). A request that finds another one
     * upgrading now leaves it alone and serves as before.
     */
    public function testAVersionBumpLeavesTheUpgradeToTheRequestHoldingTheLock(): void {
        $this->wpdb->lock_free = false;
        $this->registerHooks();

        foreach (WordPress::$actions['plugins_loaded'] as $callback) {
            $callback();
        }

        self::assertArrayNotHasKey(self::PLUGIN_SLUG.'_version', WordPress::$options);
        self::assertArrayNotHasKey(self::PLUGIN_SLUG, $this->seededInstances(), 'no EntityManager, no migration');
        self::assertFalse($this->wpdb->released_the_lock(), 'a lock this request never held is not released');
    }

    /**
     * The request may have read the old version just before another one
     * finished the upgrade. Once it holds the lock it reads the stored version
     * again, from the database rather than its option cache, and stops.
     */
    public function testAnUpgradeFinishedWhileWaitingIsNotRunAgain(): void {
        $this->wpdb->stored_version = self::VERSION;
        $this->registerHooks();

        foreach (WordPress::$actions['plugins_loaded'] as $callback) {
            $callback();
        }

        self::assertArrayNotHasKey(self::PLUGIN_SLUG, $this->seededInstances(), 'no EntityManager, no migration');
        self::assertTrue($this->wpdb->released_the_lock());
    }

    public function testActivationLeavesTheUpgradeToTheRequestHoldingTheLock(): void {
        $this->wpdb->lock_free = false;
        $this->registerHooks();

        $result = (WordPress::$activationHooks[__FILE__])();

        self::assertSame(['success' => false, 'migrations_executed' => 0, 'skipped' => true], $result);
        self::assertArrayNotHasKey(self::PLUGIN_SLUG, $this->seededInstances());
    }

    /**
     * GET_LOCK is server-wide, so the name carries the database and the site
     * prefix: two sites on one MySQL server must not block each other.
     */
    public function testTheLockIsNamedForThisDatabaseAndSite(): void {
        $this->wpdb->lock_free = false;
        $this->registerHooks();

        foreach (WordPress::$actions['plugins_loaded'] as $callback) {
            $callback();
        }

        self::assertStringContainsString("SELECT GET_LOCK(CONCAT('tangible_migrations_', MD5(CONCAT(DATABASE(), 'wp_tngtest'))), 0)", $this->wpdb->queries[0] ?? '');
    }

    /**
     * The lock as MySQL sees it: while another session holds this site's
     * lock, the hooks skip the run; once it is released, they take it.
     */
    public function testTheLockHoldsOnARealServer(): void {
        $this->requireDatabase();
        $pdo = $this->pdo();
        \assert($pdo !== null);
        $this->wpdb->forward_locks_to($pdo);
        $name = "CONCAT('tangible_migrations_', MD5(CONCAT(DATABASE(), 'wp_tngtest')))";
        $other_session = $this->pdo();
        \assert($other_session !== null);
        self::assertSame('1', (string) $other_session->query("SELECT GET_LOCK({$name}, 0)")->fetchColumn());

        $held = \Tangible\Doctrine\with_upgrade_lock(self::PLUGIN_SLUG, static fn (): string => 'ran');
        $other_session->query("SELECT RELEASE_LOCK({$name})");
        $free = \Tangible\Doctrine\with_upgrade_lock(self::PLUGIN_SLUG, static fn (): string => 'ran');

        self::assertNull($held, 'another session holds the lock: nothing runs');
        self::assertSame('ran', $free);
        self::assertSame('0', (string) $other_session->query("SELECT IS_USED_LOCK({$name}) IS NOT NULL")->fetchColumn(), 'released after the run');
    }

    private function registerHooks(): void {
        register_migration_hooks(
            pluginFile: __FILE__,
            pluginSlug: self::PLUGIN_SLUG,
            version: self::VERSION,
            entityPaths: [__DIR__.'/Fixtures/Entity'],
            migrationsConfigPath: __DIR__.'/Fixtures/migrations.php',
        );
    }

    /**
     * The hooks build their EntityManager from the WordPress DB_* constants, so
     * the positive test points those at the same throwaway database the runner
     * tests use, creating it first. Constants are process-wide, hence the
     * guards; nothing else in this suite connects through them.
     */
    private function requireDatabase(): void {
        $host = getenv('WORDPRESS_DB_HOST') ?: 'db';
        $port = (int) (getenv('WORDPRESS_DB_PORT') ?: 3306);
        $user = getenv('DOCTRINE_TEST_DB_USER') ?: 'root';
        $password = getenv('DOCTRINE_TEST_DB_PASSWORD');
        if ($password === false) {
            $password = getenv('WORDPRESS_DB_ROOT_PASSWORD') ?: '';
        }

        try {
            $pdo = new \PDO("mysql:host={$host};port={$port}", $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE DATABASE IF NOT EXISTS tangible_doctrine_test');
        } catch (\Throwable $e) {
            self::markTestSkipped('MySQL/MariaDB not reachable for integration test: '.$e->getMessage());
        }

        \defined('DB_HOST') || \define('DB_HOST', $host.':'.$port);
        \defined('DB_NAME') || \define('DB_NAME', 'tangible_doctrine_test');
        \defined('DB_USER') || \define('DB_USER', $user);
        \defined('DB_PASSWORD') || \define('DB_PASSWORD', $password);

        $this->dropFixtureTables();
    }

    private function dropFixtureTables(): void {
        $pdo = $this->pdo();
        if ($pdo === null) {
            return;
        }

        foreach (['wp_tngtest_replay_a', 'wp_tngtest_replay_b', 'doctrine_migration_versions'] as $table) {
            $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    private function tableExists(string $table): bool {
        $stmt = $this->pdo()?->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $stmt?->execute([$table]);

        return (bool) $stmt?->fetchColumn();
    }

    private function pdo(): ?\PDO {
        if (!\defined('DB_HOST')) {
            return null;
        }

        try {
            return new \PDO('mysql:host='.str_replace(':', ';port=', DB_HOST).';dbname='.DB_NAME, DB_USER, DB_PASSWORD, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function seededInstances(): array {
        return (new \ReflectionClass(EntityManagerFactory::class))->getStaticPropertyValue('instances');
    }
}
