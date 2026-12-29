<?php

declare(strict_types=1);

/**
 * File: src/Database/EntityManagerFactory.php.
 *
 * Factory for creating Doctrine EntityManager instances
 */

namespace Tangible\Doctrine;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Serializer;

class EntityManagerFactory {
    /** @var array<string, EntityManager> EntityManagers keyed by plugin_slug. */
    private static array $instances = [];

    /** @var array<string, array<string, mixed>> Configs from registerConfig(), keyed by plugin_slug. */
    private static array $configs = [];

    /** @var array<string, DoctrinePlugin> Plugins from DoctrinePlugin::register(), keyed by slug. */
    private static array $plugins = [];

    /** Slug of the first-seeded instance — the default for no-arg getInstance(). */
    private static ?string $defaultSlug = null;

    /** The plugin DoctrinePlugin::useAsDefault() named, for tests. */
    private static ?DoctrinePlugin $defaultPlugin = null;

    private static ?Serializer $serializer = null;

    /**
     * The prefix of every table this configuration's EntityManager uses:
     * the site prefix ($wpdb->prefix, which ends in an underscore, e.g.
     * "wp_"), then the plugin slug and an underscore. Without a site prefix
     * (the CLI, a migration diff) the tables are bare, e.g. "tangible_lms_".
     *
     * Builds nothing and touches no database, so a plugin can probe its own
     * tables with $wpdb before, or without, loading Doctrine, using the same
     * rule as create().
     *
     * @param array{plugin_slug?: string, table_prefix?: string} $config the keys create() reads
     */
    public static function tablePrefix(array $config): string {
        return ($config['table_prefix'] ?? '').($config['plugin_slug'] ?? 'tangible').'_';
    }

    /**
     * A separate EntityManager built from $config alone: the registry is
     * neither read nor written. For the package itself; a plugin reaches its
     * EntityManager through DoctrinePlugin.
     *
     * @internal
     *
     * @param array<string, mixed> $config
     */
    public static function create(array $config = []): EntityManager {
        // Determine if we're in development mode
        $isDev = self::isDevelopmentMode($config);

        // Get database configuration
        $dbConfig = self::getDatabaseConfig($config, $isDev);

        // The server's version, when the caller knows it, so DBAL picks the
        // platform without connecting.
        if (isset($config['server_version'])) {
            $dbConfig['connection']['serverVersion'] = (string) $config['server_version'];
        }

        // Auto-create database if it doesn't exist (enabled by default in dev mode)
        $autoCreateDb = $config['auto_create_database'] ?? $isDev;
        if ($autoCreateDb) {
            self::ensureDatabaseExists($dbConfig['connection']);
        }

        // Setup Doctrine
        $paths = $config['entity_paths'] ?? [__DIR__.'/../Entity/'];
        $isDevMode = $dbConfig['dev_mode'] ?? false;
        $plugin_slug = $config['plugin_slug'] ?? 'tangible';

        // Set proxy directory - use a writable location
        $proxyDir = $config['proxy_dir'] ?? self::resolveProxyDir($plugin_slug);

        // Metadata, query and result cache, namespaced by cache_version and
        // table prefix so it never serves another release's or site's entries.
        $cache = MetadataCachePool::create($config, (bool) $isDevMode);

        $mappingType = $config['mapping_type'] ?? 'attribute';

        if ($mappingType === 'xml') {
            $doctrineConfig = ORMSetup::createXMLMetadataConfiguration(
                $paths,
                $isDevMode,
                $proxyDir,
                $cache
            );
        } else {
            $doctrineConfig = ORMSetup::createAttributeMetadataConfiguration(
                $paths,
                $isDevMode,
                $proxyDir,
                $cache
            );
        }

        // In dev/tests, regenerate proxies only when the file is missing
        // or the entity has changed — not on every request. This keeps
        // dev ergonomics (entity edits picked up automatically) while
        // not requiring the proxy directory to be writable when valid
        // pre-generated proxies are already present (e.g. CI runs that
        // generate proxies on the host before mounting the volume into
        // a container running as a different user).
        if ($isDevMode || (\defined('WP_TESTS_DIR') && WP_TESTS_DIR)) {
            $doctrineConfig->setAutoGenerateProxyClasses(
                ProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS_OR_CHANGED,
            );
        } else {
            // Production: write a proxy when its file is missing. The runner
            // generates proxies on activation and on a version bump only, so
            // a wiped cache directory (host cleanup, a reinstall of the same
            // version, a temp-dir fallback) would otherwise fatal on the first
            // entity load. Existing files are never checked or rewritten.
            $doctrineConfig->setAutoGenerateProxyClasses(
                ProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS,
            );
        }

        // Set naming strategy
        $naming_strategy_prefix = self::tablePrefix($config);
        $doctrineConfig->setNamingStrategy(new NamingStrategy($naming_strategy_prefix));

        // Middlewares: table prefix rewriter (always) + query logger (dev only)
        $barePrefix = $plugin_slug.'_';
        $middlewares = [
            new TablePrefixMiddleware($barePrefix, $naming_strategy_prefix),
        ];

        if (\defined('SAVEQUERIES') && SAVEQUERIES) {
            $middlewares[] = new WordPressQueryLogger();
        }

        $doctrineConfig->setMiddlewares($middlewares);

        // Create connection
        $connection = DriverManager::getConnection($dbConfig['connection'], $doctrineConfig);

        // A flush inside a command's transaction is a nested transaction.
        // Without savepoints a failed one marks the whole outer transaction
        // rollback-only, so nothing after it in that transaction can commit.
        // DBAL 4 always nests with savepoints; DBAL 3 deprecates doing without.
        $connection->setNestTransactionsWithSavepoints(true);

        // Tables in 'excluded_tables' share our prefix but are owned by another
        // component (e.g. the tangible-ddd framework installs its own tables via
        // raw SQL). Hide them from schema introspection so migration:diff does
        // not emit DROP TABLE for unmapped tables.
        $excluded_tables = $config['excluded_tables'] ?? [];
        $excluded_full_names = array_map(
            static fn (string $bare_name): string => $naming_strategy_prefix.$bare_name,
            $excluded_tables,
        );

        $connectionConfig = $connection->getConfiguration();
        $connectionConfig->setSchemaAssetsFilter(static function ($asset) use ($naming_strategy_prefix, $excluded_full_names) {
            if ($asset === 'doctrine_migration_versions') {
                return true;
            }

            if (!str_starts_with($asset, $naming_strategy_prefix)) {
                return false;
            }

            return !\in_array($asset, $excluded_full_names, true);
        });

        return new EntityManager($connection, $doctrineConfig);
    }

    /**
     * Remember a plugin's configuration (incl. plugin_slug) without building
     * its EntityManager. getInstanceForPlugin() builds it on first use, so a
     * request that never touches the plugin's tables never pays for it: the
     * ORM's classes, and a Redis connection when WP_REDIS_USER_SESSION_HOST
     * is defined.
     *
     * A later getInstance() call for the plugin starts from this config;
     * the keys it passes win.
     *
     * @deprecated 0.2 Use DoctrinePlugin::register() with the plugin's doctrine.php.
     *
     * @param array<string, mixed> $config
     */
    public static function registerConfig(array $config): void {
        Deprecations::report('registerConfig', 'EntityManagerFactory::registerConfig() is deprecated: register the plugin with DoctrinePlugin::register() instead.');

        $slug = $config['plugin_slug'] ?? null;
        if (!\is_string($slug) || $slug === '') {
            throw new \InvalidArgumentException('registerConfig() needs a plugin_slug.');
        }

        self::$configs[$slug] = $config;
        self::$defaultSlug ??= $slug;
    }

    /**
     * Register a plugin. A second registration of the same identity at the
     * same version returns the first; anything else under the slug throws:
     * two identities, or two versions (two copies of the plugin loaded),
     * would build one EntityManager for code it does not describe.
     *
     * @internal through DoctrinePlugin::register()
     */
    public static function registerPlugin(DoctrinePlugin $plugin): DoctrinePlugin {
        $slug = $plugin->slug();
        $registered = self::$plugins[$slug] ?? null;

        if ($registered === null) {
            return self::$plugins[$slug] = $plugin;
        }

        if (!$registered->equals($plugin)) {
            throw new \LogicException(\sprintf('Another Doctrine identity is already registered as "%s".', $slug));
        }

        $version = $plugin->config()['cache_version'] ?? null;
        $registeredVersion = $registered->config()['cache_version'] ?? null;
        if ($version !== $registeredVersion) {
            throw new \LogicException(\sprintf('"%s" is already registered at version %s, not %s.', $slug, (string) $registeredVersion, (string) $version));
        }

        return $registered;
    }

    /** @internal through DoctrinePlugin::get() */
    public static function getPluginBySlug(string $plugin_slug): ?DoctrinePlugin {
        return self::$plugins[$plugin_slug] ?? null;
    }

    /** @internal through DoctrinePlugin::useAsDefault() */
    public static function setDefaultPlugin(?DoctrinePlugin $plugin): void {
        self::$defaultPlugin = $plugin;
    }

    /** @internal for UsesDoctrine */
    public static function getDefaultPlugin(): ?DoctrinePlugin {
        return self::$defaultPlugin;
    }

    /**
     * Get (or lazily create) the EntityManager for a plugin, keyed by
     * `plugin_slug`. Multiple Doctrine-using plugins coexist in one WordPress
     * process, so a single shared instance would make the second plugin query
     * the first plugin's tables. Each plugin registers its config at
     * plugins_loaded (registerConfig()), or seeds its instance by calling
     * this with its config (incl. plugin_slug).
     *
     * A call without a plugin_slug returns the first-seeded ("default")
     * instance, preserving the single-instance behaviour for callers without
     * plugin context, as long as at most one plugin has registered or seeded.
     * With two or more, which one came first depends on plugin load order, so
     * the call throws instead of handing one plugin the other's tables.
     *
     * @deprecated 0.2 Use DoctrinePlugin::get($slug)->entityManager(), or
     *             DoctrinePlugin::fromFile($path)->withContext($context) outside the plugin.
     *
     * @param array<string, mixed> $config
     */
    public static function getInstance(array $config = []): EntityManager {
        if (!isset($config['plugin_slug'])) {
            Deprecations::report('getInstance-without-slug', 'EntityManagerFactory::getInstance() without a plugin_slug is deprecated: name the plugin with DoctrinePlugin::get($slug).');
        }

        if (array_diff_key($config, ['plugin_slug' => true]) !== []) {
            Deprecations::report('getInstance-config', 'Passing a config to EntityManagerFactory::getInstance() is deprecated: the plugin states it once, in doctrine.php, and a context sets the connection (DoctrinePlugin::withContext()).');
        }

        return self::legacyInstance($config);
    }

    /**
     * getInstance() without its deprecation reports, for the deprecated
     * paths that still lead there (register_migration_hooks(), the slug
     * fallback), so one deprecated call reports once.
     *
     * @internal
     *
     * @param array<string, mixed> $config
     */
    public static function legacyInstance(array $config = []): EntityManager {
        // A registered plugin's identity wins over any config passed here.
        $requested = $config['plugin_slug'] ?? null;
        if (\is_string($requested) && isset(self::$plugins[$requested])) {
            return self::getInstanceForPlugin($requested);
        }

        $known = \count(self::$instances + self::$configs + self::$plugins);
        if (!isset($config['plugin_slug']) && $known >= 2) {
            throw new \RuntimeException(\sprintf('Ambiguous EntityManager: getInstance() was called without a plugin_slug while %d plugins have registered one. Pass the plugin_slug, or use getInstanceForPlugin().', $known));
        }

        $slug = $config['plugin_slug'] ?? self::$defaultSlug ?? 'tangible';

        if (!isset(self::$instances[$slug])) {
            self::$instances[$slug] = self::create(array_merge(self::$configs[$slug] ?? [], $config));
            self::$defaultSlug ??= $slug;
        }

        return self::$instances[$slug];
    }

    /**
     * Retrieve the already-seeded EntityManager for a plugin by slug. Used by
     * each plugin's DI container to inject the correct EntityManager into its
     * IDoctrineAware repositories (the slug is a compile-safe constant — no
     * runtime paths are baked into a compiled container).
     */
    public static function getInstanceForPlugin(string $plugin_slug): EntityManager {
        if (isset(self::$instances[$plugin_slug])) {
            return self::$instances[$plugin_slug];
        }

        // A registered plugin's config is read now, so the site's table
        // prefix is the current one.
        if (isset(self::$plugins[$plugin_slug])) {
            return self::$instances[$plugin_slug] = self::create(self::$plugins[$plugin_slug]->config());
        }

        if (isset(self::$configs[$plugin_slug])) {
            return self::legacyInstance(['plugin_slug' => $plugin_slug]);
        }

        // Neither seeded nor registered under this slug. With two or more
        // plugins known, the slug is genuinely wrong and guessing would query
        // another plugin's tables — fail loudly. With zero or one there is no
        // ambiguity: a single-Doctrine-plugin runtime, the container smoke
        // test (seeds none, never queries), or integration tests that seed
        // under a *_test slug. Fall back to the default/lazy instance.
        $known = \count(self::$instances + self::$configs + self::$plugins);
        if ($known >= 2) {
            throw new \RuntimeException(\sprintf('No EntityManager registered for plugin "%s" while %d are; refusing to guess. Ensure the plugin registers itself with DoctrinePlugin::register() when it loads.', $plugin_slug, $known));
        }

        return self::getInstance();
    }

    /**
     * The plugin's EntityManager, replaced by a new one if it is closed.
     *
     * Doctrine closes an EntityManager for good when a flush fails or a
     * wrapInTransaction() callback throws. Every repository of the plugin
     * resolves the same instance on each call, so one refused write would
     * otherwise fail every write after it in the PHP process: the rest of an
     * outbox batch, or of a loop of commands. The replacement shares the
     * closed one's connection and configuration (no new database connection),
     * and starts with an empty identity map, as after clear().
     *
     * Resolves the instance the way getInstanceForPlugin() does, so a slug
     * that falls back to the default instance reopens that one.
     */
    public static function reopenIfClosed(?string $plugin_slug = null): EntityManager {
        if ($plugin_slug === null) {
            Deprecations::report('reopenIfClosed-without-slug', 'EntityManagerFactory::reopenIfClosed() without a plugin_slug is deprecated: use DoctrinePlugin::get($slug)->reopenIfClosed().');
        }

        $current = $plugin_slug !== null ? self::getInstanceForPlugin($plugin_slug) : self::legacyInstance();
        if ($current->isOpen()) {
            return $current;
        }

        $reopened = new EntityManager($current->getConnection(), $current->getConfiguration(), $current->getEventManager());
        $slug = array_search($current, self::$instances, true);
        if ($slug !== false) {
            self::$instances[$slug] = $reopened;
        }

        return $reopened;
    }

    /**
     * Empty the identity map of every EntityManager built so far, closed ones
     * included (clearing one is harmless).
     *
     * A process that runs one job after another (Action Scheduler's queue
     * runner) keeps each plugin's EntityManager, and with it every entity an
     * earlier job loaded. A later find() returns that copy without reading
     * the row again, even with a pessimistic lock, which locks the row but
     * keeps the stale fields. Call this between jobs, never inside one: an
     * entity loaded before the call is no longer managed after it.
     */
    public static function clearInstances(): void {
        foreach (self::$instances as $em) {
            $em->clear();
        }
    }

    public static function getSerializer(): Serializer {
        if (self::$serializer === null) {
            $encoders = [new JsonEncoder()];
            $normalizers = [
                new ArrayDenormalizer(),
                new SnakeCaseObjectNormalizer(),
            ];
            self::$serializer = new Serializer($normalizers, $encoders);
        }

        return self::$serializer;
    }

    private static function isDevelopmentMode(array $config): bool {
        // Check explicit config first
        if (isset($config['dev_mode'])) {
            return (bool) $config['dev_mode'];
        }

        // Check if CLI mode (for doctrine commands)
        if (\PHP_SAPI === 'cli') {
            return true;
        }

        // Check WordPress debug constant
        if (\defined('WP_DEBUG') && WP_DEBUG) {
            return true;
        }

        return false;
    }

    private static function getDatabaseConfig(array $config, bool $isDev): array {
        // A context's connection (DoctrinePlugin::withContext()), whatever
        // the dev mode.
        if (isset($config['connection'])) {
            return [
                'connection' => $config['connection'],
                'dev_mode' => $isDev,
            ];
        }

        // The deprecated dev_connection is read in dev mode only.
        if ($isDev && isset($config['dev_connection'])) {
            // Use development database configuration
            return [
                'connection' => $config['dev_connection'],
                'dev_mode' => true,
            ];
        }

        // Use WordPress database configuration. DB_HOST is WordPress notation
        // (host, host:port, host:/socket, [ipv6]:port); pdo_mysql wants the
        // parts spelled out, see resolveDbEndpoint().
        $endpoint = self::resolveDbEndpoint(
            \defined('DB_HOST') ? (string) DB_HOST : 'localhost',
            (string) \ini_get('mysqli.default_port'),
        );

        $connection = [
            'driver' => 'pdo_mysql',
            'host' => $endpoint['host'],
            'dbname' => \defined('DB_NAME') ? DB_NAME : '',
            'user' => \defined('DB_USER') ? DB_USER : '',
            'password' => \defined('DB_PASSWORD') ? DB_PASSWORD : '',
            'charset' => \defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4',
        ];

        if ($endpoint['port'] !== null) {
            $connection['port'] = $endpoint['port'];
        }

        if ($endpoint['unix_socket'] !== null) {
            $connection['unix_socket'] = $endpoint['unix_socket'];
        }

        return [
            'connection' => $connection,
            'dev_mode' => $isDev,  // Use the detected dev mode, not hardcoded false
        ];
    }

    /**
     * Resolve WordPress's DB_HOST notation into an explicit pdo_mysql endpoint.
     *
     * WordPress accepts "host", "host:port", "host:/path/to/socket",
     * "host:port:/socket", "[ipv6]:port" and a bare IPv6 literal, and its
     * mysqli layer also honours PHP's `mysqli.default_port`. pdo_mysql does
     * none of that: handed the raw constant it treats "localhost:10095" as a
     * host name, so every non-3306 setup (managed hosts, Local by Flywheel)
     * fails to connect while WordPress itself is fine.
     *
     * When WordPress is loaded the split is `$wpdb->parse_db_host()` itself,
     * so this cannot drift from what WordPress connected with. The fallback
     * parser, for the CLI and the tests, follows the same steps.
     *
     * @param string $iniDefaultPort `mysqli.default_port`, used for a bare host; pdo_mysql has no default-port setting of its own
     *
     * @return array{host: string, port: ?int, unix_socket: ?string}
     */
    public static function resolveDbEndpoint(string $dbHost, string $iniDefaultPort = ''): array {
        $endpoint = self::parseDbHostWithWordPress($dbHost) ?? self::parseDbHost($dbHost);

        if ($endpoint['port'] === null && $endpoint['unix_socket'] === null && ctype_digit($iniDefaultPort) && (int) $iniDefaultPort > 0) {
            $endpoint['port'] = (int) $iniDefaultPort;
        }

        return $endpoint;
    }

    /**
     * @return ?array{host: string, port: ?int, unix_socket: ?string} null when WordPress is not loaded or could not parse the value
     */
    private static function parseDbHostWithWordPress(string $dbHost): ?array {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!\is_object($wpdb) || !method_exists($wpdb, 'parse_db_host')) {
            return null;
        }

        $parts = $wpdb->parse_db_host($dbHost);

        if (!\is_array($parts)) {
            return null;
        }

        [$host, $port, $socket] = $parts;

        return [
            'host' => \is_string($host) && $host !== '' ? $host : 'localhost',
            'port' => $port !== null && $port !== '' ? (int) $port : null,
            'unix_socket' => \is_string($socket) && $socket !== '' ? $socket : null,
        ];
    }

    /**
     * The same split as wpdb::parse_db_host(): the socket is peeled off the
     * right first (":/" starts it), then a host with more than one colon is
     * an IPv6 address, optionally bracketed with a port, and anything else
     * is host or host:port. Brackets are notation pdo_mysql does not want.
     *
     * @return array{host: string, port: ?int, unix_socket: ?string}
     */
    private static function parseDbHost(string $dbHost): array {
        $host = $dbHost;
        $port = null;
        $socket = null;

        $socketPos = strpos($host, ':/');

        if ($socketPos !== false) {
            $socket = substr($host, $socketPos + 1);
            $host = substr($host, 0, $socketPos);
        }

        if (substr_count($host, ':') > 1) {
            if (preg_match('/^\[?([0-9a-fA-F:]+)\]?(?::(\d+))?$/', $host, $m)) {
                $host = $m[1];
                $port = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
            }
        } elseif (str_contains($host, ':')) {
            [$host, $suffix] = explode(':', $host, 2);

            if (ctype_digit($suffix)) {
                $port = (int) $suffix;
            }
        }

        return [
            'host' => $host !== '' ? $host : 'localhost',
            'port' => $port,
            'unix_socket' => $socket !== null && $socket !== '' ? $socket : null,
        ];
    }

    /** Forget every EntityManager and every registered config. */
    public static function reset(): void {
        self::$instances = [];
        self::$configs = [];
        self::$plugins = [];
        self::$defaultSlug = null;
        self::$defaultPlugin = null;
    }

    /**
     * Evict a single plugin's EntityManager so its next getInstance()
     * rebuilds with fresh metadata — WITHOUT touching the other plugins'
     * instances. A global reset() here once let one plugin's version-bump
     * migration wipe every seeded instance mid-boot; the single survivor
     * re-seeded was then served to the other plugin by the
     * getInstanceForPlugin() single-instance fallback, which queried the
     * wrong table prefix.
     *
     * The plugin's registered config is kept, so it is rebuilt from it.
     */
    public static function resetForPlugin(string $plugin_slug): void {
        unset(self::$instances[$plugin_slug]);

        if (self::$defaultSlug === $plugin_slug && !isset(self::$configs[$plugin_slug])) {
            self::$defaultSlug = array_key_first(self::$instances + self::$configs);
        }
    }

    /**
     * Clear a plugin's Doctrine cache (metadata, queries) in its current
     * namespace, and evict its EntityManager.
     *
     * Updates need no call: the namespace carries the plugin's cache_version,
     * see MetadataCachePool. This is for code that changed under the same
     * version, on a site that is not in dev mode. The registered config
     * supplies what $config leaves out.
     *
     * @param array<string, mixed> $config
     */
    public static function clearMetadataCache(array $config = []): void {
        $plugin_slug = $config['plugin_slug'] ?? 'tangible';
        $registered = isset(self::$plugins[$plugin_slug]) ? self::$plugins[$plugin_slug]->config() : (self::$configs[$plugin_slug] ?? []);

        try {
            MetadataCachePool::clear(array_merge($registered, $config));
        } catch (\Throwable $e) {
            if (\function_exists('error_log')) {
                error_log('[Tangible\\Doctrine] Could not clear metadata cache: '.$e->getMessage());
            }
        }

        // Evict only this plugin's instance so its next getInstance()
        // rebuilds with fresh metadata; other plugins keep theirs.
        self::resetForPlugin($plugin_slug);
    }

    /**
     * Resolve a writable proxy directory, trying candidates in order:
     * 1. WP_CONTENT_DIR/cache/{slug}/doctrine_proxies (reliable on all WP hosts)
     * 2. System temp directory (always writable, but ephemeral)
     */
    private static function resolveProxyDir(string $pluginSlug): string {
        $candidates = [];

        if (\defined('WP_CONTENT_DIR')) {
            $candidates[] = WP_CONTENT_DIR.'/cache/'.$pluginSlug.'/doctrine_proxies';
        }

        $candidates[] = sys_get_temp_dir().'/'.$pluginSlug.'_doctrine_proxies';

        foreach ($candidates as $dir) {
            if (is_dir($dir) && is_writable($dir)) {
                return $dir;
            }

            if (@mkdir($dir, 0755, true) && is_writable($dir)) {
                return $dir;
            }
        }

        // Last resort — sys_get_temp_dir() should always work,
        // but if mkdir failed above, return it anyway and let Doctrine report the error.
        return end($candidates);
    }

    /**
     * Ensure the database exists, creating it if necessary.
     *
     * Connects to MySQL without specifying a database and runs
     * CREATE DATABASE IF NOT EXISTS.
     *
     * @param array{driver?: string, host?: string, port?: int, user?: string, password?: string, dbname?: string, charset?: string} $connectionParams
     */
    private static function ensureDatabaseExists(array $connectionParams): void {
        $dbName = $connectionParams['dbname'] ?? '';
        if ($dbName === '') {
            return;
        }

        // Connect without database to create it
        $tmpParams = $connectionParams;
        unset($tmpParams['dbname']);

        try {
            $tmpConnection = DriverManager::getConnection($tmpParams);
            $schemaManager = $tmpConnection->createSchemaManager();
            $databases = $schemaManager->listDatabases();

            if (!\in_array($dbName, $databases, true)) {
                $schemaManager->createDatabase($dbName);
            }

            $tmpConnection->close();
        } catch (\Exception $e) {
            // Log but don't fail - the database might already exist
            // or we might not have CREATE DATABASE privileges
            if (\function_exists('error_log')) {
                error_log('[Tangible\\Doctrine] Could not ensure database exists: '.$e->getMessage());
            }
        }
    }
}
