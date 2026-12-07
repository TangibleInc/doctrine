<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

/**
 * Helper functions for setting up WordPress migration hooks.
 *
 * Usage in plugin main file:
 *
 * ```php
 * use Tangible\Doctrine\EntityManagerFactory;
 * use Tangible\Doctrine\MigrationRunner;
 * use function Tangible\Doctrine\register_migration_hooks;
 *
 * register_migration_hooks(
 *     pluginFile: __FILE__,
 *     pluginSlug: 'tangible_lms',
 *     version: TANGIBLE_LMS_VERSION,
 *     entityPaths: [__DIR__ . '/src/Infrastructure/Persistence/Doctrine/Entity'],
 *     migrationsConfigPath: __DIR__ . '/migrations.php',
 * );
 * ```
 */

/**
 * Register WordPress hooks for automatic migration execution.
 *
 * @param string $pluginFile Path to main plugin file (__FILE__)
 * @param string $pluginSlug Plugin slug for option names and table prefixes
 * @param string $version Current plugin version
 * @param string[] $entityPaths Paths to Doctrine entity directories
 * @param string $migrationsConfigPath Path to migrations.php config file
 * @param string[] $excludedTables Bare table names (without prefix) that share the plugin prefix
 *                                 but are owned by another component. Hidden from Doctrine's
 *                                 schema introspection so migration:diff will not emit DROPs.
 * @param array<callable():void> $initializers Callbacks run before Doctrine migrations on activation and
 *                                             version bump. Use for framework-bootstrap SQL (e.g. tangible-ddd's
 *                                             install_tables). Must be idempotent (CREATE TABLE IF NOT EXISTS).
 *
 * A plugin whose schema is optional on some sites (a feature the site has not
 * turned on) can hold the migrations back with the
 * `{$pluginSlug}_should_run_migrations` filter. While it returns false nothing
 * runs — no initializer, no migration, no table — and the version option is
 * left unstored, so the run happens on the first request where the filter
 * returns true again. The filter must be registered before `plugins_loaded`
 * priority 5 and must not touch the ORM, since the tables may not exist.
 *
 * One request upgrades at a time. Until the run records the new version,
 * every request sees the old one, and without a lock they all upgraded at
 * once: their initializers and migrations raced, and every one but the first
 * failed. The run now holds a MySQL named lock and a request that cannot take
 * it skips the upgrade, serving with the schema it finds, as it would have
 * while the other run was under way. The lock is taken without waiting.
 */
function register_migration_hooks(
    string $pluginFile,
    string $pluginSlug,
    string $version,
    array $entityPaths,
    string $migrationsConfigPath,
    array $excludedTables = [],
    array $initializers = [],
): void {
    $shouldRunMigrations = static fn (): bool => (bool) apply_filters($pluginSlug.'_should_run_migrations', true);

    // Only store version once migrations succeed, so they retry on next
    // load. Recording it on the activation run too keeps the plugins_loaded
    // version check below from re-firing on the first regular boot after
    // activation — that re-run evicted EntityManager state mid-boot for no
    // schema benefit.
    $runMigrations = static function () use ($pluginSlug, $entityPaths, $migrationsConfigPath, $excludedTables, $initializers, $version, $shouldRunMigrations): array {
        global $wpdb;

        if (!$shouldRunMigrations()) {
            return [
                'success' => false,
                'migrations_executed' => 0,
                'skipped' => true,
            ];
        }

        $em = EntityManagerFactory::getInstance([
            'entity_paths' => $entityPaths,
            'plugin_slug' => $pluginSlug,
            'table_prefix' => $wpdb->prefix,
            'excluded_tables' => $excludedTables,
        ]);

        $runner = new MigrationRunner($em, $migrationsConfigPath, $pluginSlug, $initializers);

        $result = $runner->runPendingMigrations();

        if ($result['success']) {
            update_option($pluginSlug.'_version', $version, true);
        }

        return $result;
    };

    $skipped = [
        'success' => false,
        'migrations_executed' => 0,
        'skipped' => true,
    ];

    // Run on plugin activation
    register_activation_hook($pluginFile, static function () use ($pluginSlug, $runMigrations, $shouldRunMigrations, $skipped): array {
        if (!$shouldRunMigrations()) {
            return $skipped;
        }

        return with_upgrade_lock($pluginSlug, $runMigrations) ?? $skipped;
    });

    // Run on version update
    add_action('plugins_loaded', static function () use ($pluginSlug, $entityPaths, $version, $runMigrations, $shouldRunMigrations): void {
        $storedVersion = get_option($pluginSlug.'_version');

        // Checked here as well so a held-back site does not evict its
        // EntityManager on every request.
        if (version_compare($version, $storedVersion ?: '0.0.0', 'gt') && $shouldRunMigrations()) {
            with_upgrade_lock($pluginSlug, static function () use ($pluginSlug, $entityPaths, $version, $runMigrations): array {
                // Another request may have finished the upgrade after this
                // one read the version above.
                if (!version_compare($version, stored_version($pluginSlug) ?: '0.0.0', 'gt')) {
                    return [];
                }

                // Clear stale metadata cache before running migrations
                EntityManagerFactory::clearMetadataCache([
                    'entity_paths' => $entityPaths,
                    'plugin_slug' => $pluginSlug,
                ]);

                return $runMigrations();
            });
        }
    }, 5); // Priority 5 to run before most other plugins_loaded hooks
}

/**
 * Run $run while holding this site's upgrade lock for the plugin, or return
 * null without running it when another request holds the lock.
 *
 * GET_LOCK is server-wide, so the name carries the database and the table
 * prefix (hashed: lock names are capped at 64 characters), and two sites on
 * one MySQL server never block each other.
 *
 * @param callable(): mixed $run
 *
 * @return mixed what $run returned, or null when it did not run
 *
 * @internal
 */
function with_upgrade_lock(string $pluginSlug, callable $run): mixed {
    global $wpdb;

    $name = $wpdb->prepare("CONCAT('tangible_migrations_', MD5(CONCAT(DATABASE(), %s)))", $wpdb->prefix.$pluginSlug);
    if ((string) $wpdb->get_var("SELECT GET_LOCK({$name}, 0)") !== '1') {
        return null;
    }

    try {
        return $run();
    } finally {
        $wpdb->get_var("SELECT RELEASE_LOCK({$name})");
    }
}

/**
 * The stored version as the database has it now. get_option() answers from
 * this request's option cache, which cannot see another request's update.
 *
 * @internal
 */
function stored_version(string $pluginSlug): string {
    global $wpdb;

    return (string) $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
        $pluginSlug.'_version',
    ));
}

/**
 * Create a MigrationRunner instance for manual migration control.
 *
 * @param string $pluginSlug Plugin slug for option names and table prefixes
 * @param string[] $entityPaths Paths to Doctrine entity directories
 * @param string $migrationsConfigPath Path to migrations.php config file
 * @param string[] $excludedTables Bare table names hidden from Doctrine schema introspection
 * @param array<callable():void> $initializers Callbacks run before Doctrine migrations. Must be idempotent.
 */
function create_migration_runner(
    string $pluginSlug,
    array $entityPaths,
    string $migrationsConfigPath,
    array $excludedTables = [],
    array $initializers = [],
): MigrationRunner {
    global $wpdb;

    $em = EntityManagerFactory::getInstance([
        'entity_paths' => $entityPaths,
        'plugin_slug' => $pluginSlug,
        'table_prefix' => $wpdb->prefix,
        'excluded_tables' => $excludedTables,
    ]);

    return new MigrationRunner($em, $migrationsConfigPath, $pluginSlug, $initializers);
}
