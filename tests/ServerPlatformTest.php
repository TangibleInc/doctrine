<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\EntityManagerFactory;

/**
 * The platform an EntityManager from the factory gets on a live MariaDB.
 *
 * The middlewares hid the server version from DBAL, so MariaDB got the
 * generic MySQLPlatform and its schema was read by MySQL's rules: a nullable
 * DATETIME introspected with the string 'NULL' as its default, and the
 * Migrations CLI found doctrine_migration_versions out of date on every run
 * (#549).
 *
 * Runs against the server in WORDPRESS_DB_HOST (the dev container's by
 * default) and skips when none is reachable or it isn't MariaDB.
 */
final class ServerPlatformTest extends TestCase {
    private const TABLE = 'tngtest_platform_probe';
    private const PREFIXED_TABLE = 'wp_tngtest_platform_probe';

    private ?EntityManager $em = null;

    protected function setUp(): void {
        $this->em = $this->makeEntityManager();
        $version = (string) $this->pdo()->query('SELECT VERSION()')->fetchColumn();
        if (stripos($version, 'mariadb') === false) {
            self::markTestSkipped('The server is not MariaDB: '.$version);
        }
    }

    protected function tearDown(): void {
        if ($this->em !== null) {
            $this->pdo()->exec('DROP TABLE IF EXISTS `'.self::PREFIXED_TABLE.'`');
            $this->em->getConnection()->close();
        }

        EntityManagerFactory::reset();
        $this->em = null;
    }

    public function testTheEntityManagerGetsMariaDBsPlatform(): void {
        \assert($this->em !== null);

        self::assertInstanceOf(MariaDBPlatform::class, $this->em->getConnection()->getDatabasePlatform());
    }

    public function testANullableDatetimeIntrospectsWithoutADefault(): void {
        \assert($this->em !== null);
        $connection = $this->em->getConnection();
        $connection->executeStatement('CREATE TABLE '.self::TABLE.' (id INT NOT NULL, executed_at DATETIME DEFAULT NULL, PRIMARY KEY(id)) ENGINE = InnoDB');

        $columns = $connection->createSchemaManager()->listTableColumns(self::PREFIXED_TABLE);

        self::assertArrayHasKey('executed_at', $columns);
        self::assertNull($columns['executed_at']->getDefault());
    }

    private function pdo(): \PDO {
        \assert($this->em !== null);
        /** @var \PDO $pdo */
        $pdo = $this->em->getConnection()->getNativeConnection();

        return $pdo;
    }

    private function makeEntityManager(): EntityManager {
        $host = getenv('WORDPRESS_DB_HOST') ?: 'db';
        $port = (int) (getenv('WORDPRESS_DB_PORT') ?: 3306);
        $user = getenv('DOCTRINE_TEST_DB_USER') ?: 'root';

        $password = getenv('DOCTRINE_TEST_DB_PASSWORD');
        if ($password === false) {
            $password = getenv('WORDPRESS_DB_ROOT_PASSWORD') ?: '';
        }

        try {
            $em = EntityManagerFactory::create([
                'dev_mode' => true,
                'auto_create_database' => true,
                'dev_connection' => [
                    'driver' => 'pdo_mysql',
                    'host' => $host,
                    'port' => $port,
                    'dbname' => 'tangible_doctrine_test',
                    'user' => $user,
                    'password' => $password,
                    'charset' => 'utf8mb4',
                ],
                'entity_paths' => [__DIR__.'/Fixtures/Entity'],
                'plugin_slug' => 'tngtest',
                'table_prefix' => 'wp_',
                'proxy_dir' => sys_get_temp_dir().'/tngtest_doctrine_proxies',
            ]);

            $em->getConnection()->executeQuery('SELECT 1');

            return $em;
        } catch (\Throwable $e) {
            self::markTestSkipped('MySQL/MariaDB not reachable for integration test: '.$e->getMessage());
        }
    }
}
