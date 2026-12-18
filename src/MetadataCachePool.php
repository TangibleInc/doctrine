<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The cache of one plugin's EntityManager: entity metadata, parsed DQL and
 * (unused so far) results.
 *
 * Doctrine keys these entries by class name or by a hash of the DQL, never by
 * the code or the site that built them. An entry from an older release names
 * repositories and columns that may no longer exist, and an entry from another
 * site names that site's tables: metadata carries the full table name,
 * $wpdb->prefix included. Clearing at the right moment cannot reach every
 * copy (other web servers' APCu, APCu from the CLI, other sites on a shared
 * Redis). So the namespace carries the plugin's `cache_version` and its table
 * prefix instead: another release, a rollback, or another site simply reads
 * a namespace of its own, and the old ones expire after LIFETIME seconds.
 *
 * The backend is chosen here, never by Doctrine, whose fallback connects to
 * Memcached or Redis on 127.0.0.1 unasked:
 * - in dev mode, or without a `cache_version`, a per-request array, so a
 *   consumer that names no version is slower but never wrong;
 * - otherwise Tangible's Redis (WP_REDIS_USER_SESSION_HOST), then APCu, then
 *   the per-request array. A backend that fails to connect is skipped.
 */
final class MetadataCachePool {
    /** Seconds an entry lives on a shared backend. */
    public const LIFETIME = 86400;

    /** @var ?array<string, \Closure> backends set by a test, see useBackends() */
    private static ?array $backends = null;

    /**
     * @param array<string, mixed> $config the EntityManagerFactory config: plugin_slug, table_prefix,
     *                                     cache_version and, optionally, redis_namespace
     */
    public static function create(array $config, bool $isDevMode): CacheItemPoolInterface {
        $namespace = self::namespace($config);
        if ($isDevMode || $namespace === null) {
            return new ArrayAdapter();
        }

        return self::shared($namespace) ?? new ArrayAdapter();
    }

    /**
     * Empty the plugin's shared cache in its current namespace, whatever the
     * dev mode. Does nothing without a `cache_version` or a shared backend.
     *
     * @param array<string, mixed> $config as for create()
     */
    public static function clear(array $config): void {
        $namespace = self::namespace($config);
        if ($namespace !== null) {
            self::shared($namespace)?->clear();
        }
    }

    /**
     * The namespace for a config, or null when it names no `cache_version`.
     *
     * @param array<string, mixed> $config as for create()
     */
    public static function namespace(array $config): ?string {
        $version = $config['cache_version'] ?? null;
        if (!\is_string($version) || $version === '') {
            return null;
        }

        $base = $config['redis_namespace'] ?? 'dc2_'.($config['plugin_slug'] ?? 'tangible');

        // Hashed: Redis allows only [-+_.A-Za-z0-9] in a namespace, and a
        // version string may hold anything.
        return $base.'_'.substr(sha1($version."\0".EntityManagerFactory::tablePrefix($config)), 0, 12);
    }

    /**
     * Replace the backends, tried in order, each given the namespace and the
     * lifetime and returning a pool or null when it is not available; null
     * restores the defaults.
     *
     * @param ?array<string, \Closure> $backends each fn(string $namespace, int $lifetime): ?CacheItemPoolInterface
     *
     * @internal for tests: the defaults need the redis and apcu extensions
     */
    public static function useBackends(?array $backends): void {
        self::$backends = $backends;
    }

    private static function shared(string $namespace): ?CacheItemPoolInterface {
        foreach (self::$backends ?? self::defaultBackends() as $name => $backend) {
            try {
                $pool = $backend($namespace, self::LIFETIME);
            } catch (\Throwable $e) {
                if (\function_exists('error_log')) {
                    error_log(\sprintf('[Tangible\\Doctrine] %s cache unavailable, trying the next one: %s', $name, $e->getMessage()));
                }

                continue;
            }

            if ($pool !== null) {
                return $pool;
            }
        }

        return null;
    }

    /** @return array<string, \Closure> each fn(string $namespace, int $lifetime): ?CacheItemPoolInterface */
    private static function defaultBackends(): array {
        return [
            'Redis' => static function (string $namespace, int $lifetime): ?CacheItemPoolInterface {
                if (!\defined('WP_REDIS_USER_SESSION_HOST') || !\extension_loaded('redis')) {
                    return null;
                }

                $redis = new \Redis();
                if (!$redis->connect((string) WP_REDIS_USER_SESSION_HOST)) {
                    throw new \RuntimeException('could not connect to '.WP_REDIS_USER_SESSION_HOST);
                }

                return new RedisAdapter($redis, $namespace, $lifetime);
            },
            'APCu' => static fn (string $namespace, int $lifetime): ?CacheItemPoolInterface => ApcuAdapter::isSupported()
                ? new ApcuAdapter($namespace, $lifetime)
                : null,
        ];
    }
}
