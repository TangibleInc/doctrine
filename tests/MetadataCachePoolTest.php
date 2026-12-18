<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Tangible\Doctrine\MetadataCachePool;

/**
 * Which pool a plugin's EntityManager caches in, and under which namespace.
 * The real backends need the redis and apcu extensions, so these tests
 * replace them with array pools that record what they were given.
 */
final class MetadataCachePoolTest extends TestCase {
    /** @var list<array{string, string, int}> backend name, namespace, lifetime */
    private array $calls = [];

    protected function tearDown(): void {
        MetadataCachePool::useBackends(null);
    }

    /** @return array<string, mixed> */
    private function config(array $overrides = []): array {
        return array_merge([
            'plugin_slug' => 'tngtest',
            'table_prefix' => 'wp_',
            'cache_version' => '1.2.0',
        ], $overrides);
    }

    /**
     * @param array<string, CacheItemPoolInterface|\Throwable|null> $results what each backend returns, or throws
     */
    private function backends(array $results): void {
        $backends = [];
        foreach ($results as $name => $result) {
            $backends[$name] = function (string $namespace, int $lifetime) use ($name, $result): ?CacheItemPoolInterface {
                $this->calls[] = [$name, $namespace, $lifetime];
                if ($result instanceof \Throwable) {
                    throw $result;
                }

                return $result;
            };
        }

        MetadataCachePool::useBackends($backends);
    }

    public function testTheFirstAvailableBackendServesTheCache(): void {
        $redis = new ArrayAdapter();
        $this->backends(['Redis' => $redis, 'APCu' => new ArrayAdapter()]);

        $this->assertSame($redis, MetadataCachePool::create($this->config(), false));
        $this->assertSame(['Redis'], array_column($this->calls, 0), 'APCu is not tried once Redis serves');
    }

    public function testAnUnavailableBackendIsSkipped(): void {
        $apcu = new ArrayAdapter();
        $this->backends(['Redis' => null, 'APCu' => $apcu]);

        $this->assertSame($apcu, MetadataCachePool::create($this->config(), false));
    }

    public function testABackendThatFailsToConnectIsSkipped(): void {
        $apcu = new ArrayAdapter();
        $this->backends(['Redis' => new \RuntimeException('Connection refused'), 'APCu' => $apcu]);

        $this->assertSame($apcu, MetadataCachePool::create($this->config(), false));
    }

    public function testWithoutABackendEachRequestCachesForItself(): void {
        $this->backends(['Redis' => null, 'APCu' => new \RuntimeException('down')]);

        $this->assertInstanceOf(ArrayAdapter::class, MetadataCachePool::create($this->config(), false));
    }

    public function testDevModeNeverUsesASharedBackend(): void {
        $this->backends(['Redis' => new ArrayAdapter()]);

        $pool = MetadataCachePool::create($this->config(), true);

        $this->assertInstanceOf(ArrayAdapter::class, $pool);
        $this->assertSame([], $this->calls);
    }

    public function testAConfigWithoutACacheVersionNeverUsesASharedBackend(): void {
        $this->backends(['Redis' => new ArrayAdapter()]);

        $config = $this->config();
        unset($config['cache_version']);
        $pool = MetadataCachePool::create($config, false);

        $this->assertInstanceOf(ArrayAdapter::class, $pool);
        $this->assertSame([], $this->calls);
        $this->assertNull(MetadataCachePool::namespace($config));
        $this->assertNull(MetadataCachePool::namespace($this->config(['cache_version' => ''])));
    }

    public function testEntriesExpireAfterTheLifetime(): void {
        $this->backends(['Redis' => new ArrayAdapter()]);

        MetadataCachePool::create($this->config(), false);

        $this->assertSame(86400, MetadataCachePool::LIFETIME);
        $this->assertSame(MetadataCachePool::LIFETIME, $this->calls[0][2]);
    }

    public function testTheBackendIsGivenTheNamespace(): void {
        $this->backends(['Redis' => new ArrayAdapter()]);

        MetadataCachePool::create($this->config(), false);

        $this->assertSame(MetadataCachePool::namespace($this->config()), $this->calls[0][1]);
    }

    public function testTheNamespaceFollowsTheVersionAndTheTablePrefix(): void {
        $namespace = MetadataCachePool::namespace($this->config());

        $this->assertSame($namespace, MetadataCachePool::namespace($this->config()), 'same code, same site');
        $this->assertNotSame($namespace, MetadataCachePool::namespace($this->config(['cache_version' => '1.2.1'])), 'another release');
        $this->assertNotSame($namespace, MetadataCachePool::namespace($this->config(['cache_version' => '1.1.9'])), 'a rollback');
        $this->assertNotSame($namespace, MetadataCachePool::namespace($this->config(['table_prefix' => 'wp_2_'])), 'another site');
        $this->assertNotSame($namespace, MetadataCachePool::namespace($this->config(['plugin_slug' => 'tngother'])), 'another plugin');
    }

    public function testTheNamespaceStartsWithThePluginsBase(): void {
        $this->assertMatchesRegularExpression('/^dc2_tngtest_[0-9a-f]{12}$/', (string) MetadataCachePool::namespace($this->config()));
        $this->assertMatchesRegularExpression(
            '/^custom_[0-9a-f]{12}$/',
            (string) MetadataCachePool::namespace($this->config(['redis_namespace' => 'custom'])),
        );
    }

    public function testAnyVersionStringMakesAValidRedisNamespace(): void {
        $namespace = (string) MetadataCachePool::namespace($this->config(['cache_version' => '1.0.0-beta+build/7 {x}:@']));

        $this->assertMatchesRegularExpression('/^[-+_.A-Za-z0-9]+$/', $namespace);
    }

    public function testClearEmptiesOnlyTheCurrentNamespace(): void {
        $server = new ArrayAdapter();
        MetadataCachePool::useBackends([
            'Redis' => static fn (string $namespace, int $lifetime): CacheItemPoolInterface => new ProxyAdapter($server, $namespace, $lifetime),
        ]);
        $current = MetadataCachePool::create($this->config(), false);
        $older = MetadataCachePool::create($this->config(['cache_version' => '1.1.0']), false);
        $current->save($current->getItem('entity')->set('current'));
        $older->save($older->getItem('entity')->set('older'));

        MetadataCachePool::clear($this->config());

        $this->assertFalse($current->getItem('entity')->isHit());
        $this->assertSame('older', $older->getItem('entity')->get());
    }

    public function testClearNeedsACacheVersion(): void {
        $this->backends(['Redis' => new ArrayAdapter()]);

        $config = $this->config();
        unset($config['cache_version']);
        MetadataCachePool::clear($config);
        $this->assertSame([], $this->calls);

        MetadataCachePool::clear($this->config());
        $this->assertSame(['Redis'], array_column($this->calls, 0));
    }
}
