<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\ORM\EntityManager;

/**
 * A plugin's Doctrine identity, stated once, and the way every context
 * reaches its EntityManager.
 *
 * The identity is what the plugin is: its slug, entity paths, proxy
 * directory and the tables it shares a prefix with but does not own. A
 * plugin keeps it in a doctrine.php that returns an array, and every context
 * reads that file: the plugin at runtime (register()), its CLI, its build
 * script and its tests (fromFile()). Contexts differ only in how they reach
 * the database (withContext()), never in what the plugin is.
 *
 * Objects never change. A registered plugin's EntityManager is the factory's
 * instance for its slug, resolved on every call, so it follows one that was
 * reopened or evicted. An unregistered one (a tool's, a test's) keeps its
 * own, which never enters the registry.
 *
 * ```php
 * // tangible-lms.php
 * $doctrine = DoctrinePlugin::register(require __DIR__.'/doctrine.php', TANGIBLE_LMS_VERSION);
 * $doctrine->registerMigrationHooks(__FILE__, __DIR__.'/migrations.php', $initializers);
 *
 * // anywhere at runtime
 * DoctrinePlugin::get('tangible_lms')->entityManager();
 *
 * // bin/doctrine-migrations, tests
 * DoctrinePlugin::fromFile(__DIR__.'/../doctrine.php')
 *     ->withContext(['connection' => $params, 'dev_mode' => true])
 *     ->entityManager();
 * ```
 */
final class DoctrinePlugin {
    /** Every identity key in a fixed order, with its default (null: required or factory's fallback). */
    private const IDENTITY = [
        'plugin_slug' => null,
        'entity_paths' => null,
        'proxy_dir' => null,
        'excluded_tables' => [],
        'mapping_type' => 'attribute',
    ];

    /** How a context reaches the database; every key is optional. */
    private const CONTEXT_KEYS = [
        'connection',
        'server_version',
        'table_prefix',
        'dev_mode',
        'cache_version',
        'auto_create_database',
    ];

    /** An unregistered plugin's own EntityManager, built on first use. */
    private ?EntityManager $ownEntityManager = null;

    /**
     * @param array<string, mixed> $identity normalized: every key of IDENTITY, in its order
     * @param array<string, mixed> $context
     */
    private function __construct(
        private readonly array $identity,
        private readonly array $context,
    ) {
    }

    /**
     * Register the plugin for this request: the runtime's single source of
     * its Doctrine identity. Call it where the plugin registers its
     * migration hooks, so it also happens on the activation request, which
     * loads the plugin after plugins_loaded has fired.
     *
     * Registering the same identity at the same version again returns the
     * registered object; a different identity or version under the slug
     * throws.
     *
     * A registered plugin never creates its database: at runtime it is
     * WordPress's, and it exists. The factory would otherwise try in dev
     * mode, which WP_DEBUG and WP-CLI turn on, opening a second connection
     * and listing the databases on every EntityManager build. Tools and
     * tests that want one created ask in their context.
     *
     * @param array<string, mixed> $identity what the plugin's doctrine.php returns
     * @param string $version the plugin's version: it keys the metadata cache and the migration hooks
     */
    public static function register(array $identity, string $version): self {
        return EntityManagerFactory::registerPlugin(
            self::fromIdentity($identity)->withContext([
                'cache_version' => $version,
                'auto_create_database' => false,
            ]),
        );
    }

    /** The registered plugin for a slug. */
    public static function get(string $slug): self {
        return EntityManagerFactory::getPluginBySlug($slug)
            ?? throw new \LogicException(\sprintf('No Doctrine plugin is registered as "%s". The plugin registers it with DoctrinePlugin::register() when it loads.', $slug));
    }

    /**
     * A plugin built from its identity file, not registered: for tools and
     * tests, which then set their context.
     */
    public static function fromFile(string $path): self {
        $identity = require $path;
        if (!\is_array($identity)) {
            throw new \InvalidArgumentException(\sprintf('%s must return the plugin\'s identity as an array.', $path));
        }

        return self::fromIdentity($identity);
    }

    /**
     * A plugin built from its identity, not registered.
     *
     * @param array<string, mixed> $identity
     */
    public static function fromIdentity(array $identity): self {
        return new self(self::normalizeIdentity($identity), []);
    }

    /**
     * The plugin repositories fall back to when nothing wired them to one.
     * For test suites, which build repositories without the container;
     * production never sets it, so an unwired repository there fails.
     * EntityManagerFactory::reset() clears it.
     */
    public static function useAsDefault(self $plugin): void {
        EntityManagerFactory::setDefaultPlugin($plugin);
    }

    /**
     * The same plugin in another context: the given keys over the current
     * context. Identity keys are rejected.
     *
     * @param array<string, mixed> $context
     */
    public function withContext(array $context): self {
        foreach (array_keys($context) as $key) {
            if (!\in_array($key, self::CONTEXT_KEYS, true)) {
                throw new \InvalidArgumentException(\sprintf('A Doctrine context does not take "%s"%s. It takes: %s.', $key, \array_key_exists($key, self::IDENTITY) ? ', which is part of the plugin\'s identity' : '', implode(', ', self::CONTEXT_KEYS)));
            }
        }

        return new self($this->identity, array_merge($this->context, $context));
    }

    public function slug(): string {
        return $this->identity['plugin_slug'];
    }

    /**
     * What the plugin is, normalized: every key present, defaults filled,
     * in a fixed order, so two identities compare with ===.
     *
     * @return array<string, mixed>
     */
    public function identity(): array {
        return $this->identity;
    }

    /** Whether two objects are the same plugin, whatever their contexts. */
    public function equals(self $other): bool {
        return $this->identity === $other->identity;
    }

    /**
     * The config EntityManagerFactory::create() builds this plugin's
     * EntityManager from, as of now: the site's table prefix is read at this
     * moment unless the context sets one. Reading it changes nothing.
     *
     * @return array<string, mixed>
     */
    public function config(): array {
        global $wpdb;

        $config = $this->identity;
        $config['table_prefix'] = $this->context['table_prefix'] ?? ($wpdb->prefix ?? '');

        foreach (['connection', 'server_version', 'dev_mode', 'cache_version', 'auto_create_database'] as $key) {
            if (\array_key_exists($key, $this->context)) {
                $config[$key] = $this->context[$key];
            }
        }

        return $config;
    }

    /** The plugin's current EntityManager. Resolve it per use; don't keep it. */
    public function entityManager(): EntityManager {
        if ($this->isRegistered()) {
            return EntityManagerFactory::getInstanceForPlugin($this->slug());
        }

        return $this->ownEntityManager ??= EntityManagerFactory::create($this->config());
    }

    /**
     * The plugin's EntityManager, replaced if a failed flush or transaction
     * closed it. See EntityManagerFactory::reopenIfClosed().
     */
    public function reopenIfClosed(): EntityManager {
        if ($this->isRegistered()) {
            return EntityManagerFactory::reopenIfClosed($this->slug());
        }

        $current = $this->entityManager();
        if ($current->isOpen()) {
            return $current;
        }

        return $this->ownEntityManager = new EntityManager($current->getConnection(), $current->getConfiguration(), $current->getEventManager());
    }

    /** Drop the plugin's EntityManager; the next use builds a new one. */
    public function reset(): void {
        if ($this->isRegistered()) {
            EntityManagerFactory::resetForPlugin($this->slug());

            return;
        }

        $this->ownEntityManager = null;
    }

    /**
     * Empty the plugin's metadata and query cache in its current namespace,
     * then drop its EntityManager. Updates need no call (the namespace
     * carries the version); this is for code changed under the same version.
     */
    public function clearCache(): void {
        try {
            MetadataCachePool::clear($this->config());
        } catch (\Throwable $e) {
            if (\function_exists('error_log')) {
                error_log('[Tangible\\Doctrine] Could not clear metadata cache: '.$e->getMessage());
            }
        }

        $this->reset();
    }

    /**
     * Run the plugin's migrations on activation and on the first request
     * after an update, with this plugin's identity and version. See
     * register_migration_hooks() for the hooks themselves.
     *
     * @param array<callable():void> $initializers run before the migrations; must be idempotent
     */
    public function registerMigrationHooks(string $pluginFile, string $migrationsConfigPath, array $initializers = []): void {
        hook_migrations(
            $pluginFile,
            $this->slug(),
            $this->version(),
            fn (): EntityManager => $this->entityManager(),
            $migrationsConfigPath,
            $initializers,
        );
    }

    /**
     * A runner for this plugin's migrations, for manual control.
     *
     * @param array<callable():void> $initializers run before the migrations; must be idempotent
     */
    public function migrationRunner(string $migrationsConfigPath, array $initializers = []): MigrationRunner {
        return new MigrationRunner($this->entityManager(), $migrationsConfigPath, $this->slug(), $initializers);
    }

    private function isRegistered(): bool {
        return EntityManagerFactory::getPluginBySlug($this->slug()) === $this;
    }

    private function version(): string {
        $version = $this->context['cache_version'] ?? null;
        if (!\is_string($version) || $version === '') {
            throw new \LogicException(\sprintf('Doctrine plugin "%s" has no version; register it with DoctrinePlugin::register($identity, $version).', $this->slug()));
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $identity
     *
     * @return array<string, mixed>
     */
    private static function normalizeIdentity(array $identity): array {
        foreach (array_keys($identity) as $key) {
            if (!\array_key_exists($key, self::IDENTITY)) {
                throw new \InvalidArgumentException(\sprintf('A Doctrine identity does not take "%s"%s. It takes: %s.', $key, \in_array($key, self::CONTEXT_KEYS, true) || $key === 'dev_connection' ? ': how to reach the database belongs to a context (withContext())' : '', implode(', ', array_keys(self::IDENTITY))));
            }
        }

        $slug = $identity['plugin_slug'] ?? null;
        if (!\is_string($slug) || $slug === '') {
            throw new \InvalidArgumentException('A Doctrine identity needs a plugin_slug.');
        }

        $paths = $identity['entity_paths'] ?? null;
        if (!\is_array($paths) || $paths === []) {
            throw new \InvalidArgumentException(\sprintf('The Doctrine identity of "%s" needs entity_paths.', $slug));
        }

        $normalized = [];
        foreach (self::IDENTITY as $key => $default) {
            $normalized[$key] = $identity[$key] ?? $default;
        }

        return $normalized;
    }
}
