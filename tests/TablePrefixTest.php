<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\EntityManagerFactory;

/**
 * The live table prefix, computed without building an EntityManager.
 *
 * Plugins probe their own tables with $wpdb before Doctrine is loaded (does
 * the schema exist, is there data). Each probe used to spell the prefix rule
 * out by hand, and when the rule moved under $wpdb->prefix a probe kept the
 * old one: MemberSync's mode resolver looked for `membersync_orgs` while the
 * runner had renamed it to `wp_membersync_orgs`. tablePrefix() is the rule
 * create() itself uses, so a probe built on it cannot drift.
 */
final class TablePrefixTest extends TestCase {
    protected function tearDown(): void {
        EntityManagerFactory::reset();
    }

    public function testThePrefixIsTheSitePrefixThenThePluginSlug(): void {
        self::assertSame(
            'wp_tngtest_',
            EntityManagerFactory::tablePrefix(['plugin_slug' => 'tngtest', 'table_prefix' => 'wp_']),
        );
    }

    public function testWithoutASitePrefixTheTablesAreBare(): void {
        // The CLI and the migration diff run outside WordPress, without $wpdb.
        self::assertSame('tngtest_', EntityManagerFactory::tablePrefix(['plugin_slug' => 'tngtest']));
        self::assertSame('tngtest_', EntityManagerFactory::tablePrefix(['plugin_slug' => 'tngtest', 'table_prefix' => '']));
    }

    public function testTheSlugDefaultsAsInCreate(): void {
        self::assertSame('wp_tangible_', EntityManagerFactory::tablePrefix(['table_prefix' => 'wp_']));
    }

    public function testTheEntityManagerUsesTheSamePrefix(): void {
        foreach (['wp_', 'wp_3_', ''] as $site_prefix) {
            $config = [
                'plugin_slug' => 'tngtest',
                'table_prefix' => $site_prefix,
                'entity_paths' => [__DIR__.'/Fixtures'],
                'proxy_dir' => sys_get_temp_dir().'/tangible-doctrine-test-proxies',
                'auto_create_database' => false,
            ];

            $strategy = EntityManagerFactory::create($config)->getConfiguration()->getNamingStrategy();

            self::assertInstanceOf(\Tangible\Doctrine\NamingStrategy::class, $strategy);
            self::assertSame(
                EntityManagerFactory::tablePrefix($config),
                $strategy->getTablePrefix(),
                "site prefix '{$site_prefix}'",
            );
        }
    }
}
