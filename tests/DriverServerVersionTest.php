<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\ServerInfoAwareConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\TablePrefixMiddleware;
use Tangible\Doctrine\WordPressQueryLogger;

/**
 * DBAL picks a platform for the server's version only when the driver says it
 * can (VersionAwarePlatformDriver) and the connection can name the version
 * (ServerInfoAwareConnection). Both middlewares wrapped the driver and its
 * connection in plain implementations, so every EntityManager got the
 * generic MySQLPlatform, MariaDB included, and introspection read MariaDB's
 * schema by MySQL's rules (#549).
 */
final class DriverServerVersionTest extends TestCase {
    /** @return iterable<string, array{Middleware}> */
    public static function middlewares(): iterable {
        yield 'table prefix' => [new TablePrefixMiddleware('tngtest_', 'wp_tngtest_')];
        yield 'query logger' => [new WordPressQueryLogger()];
    }

    /**
     * Through DBAL's own API: a known server version picks the platform
     * without connecting, but only when the driver passes the version on.
     *
     * @dataProvider middlewares
     */
    public function testAConnectionThroughTheMiddlewarePicksThePlatformForTheServer(Middleware $middleware): void {
        self::assertInstanceOf(MariaDBPlatform::class, $this->platformFor('11.8.10-MariaDB-ubu2404', [$middleware]));
        self::assertInstanceOf(MySQL80Platform::class, $this->platformFor('8.0.36', [$middleware]));
    }

    /** The order EntityManagerFactory stacks them in: the logger outside the table prefix. */
    public function testThroughBothMiddlewaresTheServerStillPicksThePlatform(): void {
        $middlewares = [new TablePrefixMiddleware('tngtest_', 'wp_tngtest_'), new WordPressQueryLogger()];

        self::assertInstanceOf(MariaDBPlatform::class, $this->platformFor('11.8.10-MariaDB', $middlewares));
    }

    /**
     * Auto-detection asks the connection for the version. DBAL 3 only asks a
     * ServerInfoAwareConnection (DBAL 4 folds its method into Connection), so
     * the doubles below implement it.
     *
     * @dataProvider middlewares
     */
    public function testTheWrappedConnectionNamesTheServersVersion(Middleware $middleware): void {
        $inner = $this->createMock(ServerInfoAwareConnection::class);
        $inner->method('getServerVersion')->willReturn('11.8.10-MariaDB');
        $driver = $this->createMock(Driver::class);
        $driver->method('connect')->willReturn($inner);

        $connection = $middleware->wrap($driver)->connect([]);

        self::assertInstanceOf(ServerInfoAwareConnection::class, $connection);
        self::assertSame('11.8.10-MariaDB', $connection->getServerVersion());
    }

    /** Stacked as the factory stacks them, the version reaches the outermost connection. */
    public function testStackedTheVersionReachesTheOutermostConnection(): void {
        $inner = $this->createMock(ServerInfoAwareConnection::class);
        $inner->method('getServerVersion')->willReturn('11.8.10-MariaDB');
        $base = $this->createMock(Driver::class);
        $base->method('connect')->willReturn($inner);

        $driver = (new WordPressQueryLogger())->wrap((new TablePrefixMiddleware('tngtest_', 'wp_tngtest_'))->wrap($base));
        $connection = $driver->connect([]);

        self::assertInstanceOf(ServerInfoAwareConnection::class, $connection);
        self::assertSame('11.8.10-MariaDB', $connection->getServerVersion());
    }

    /** @param list<Middleware> $middlewares */
    private function platformFor(string $serverVersion, array $middlewares): AbstractPlatform {
        $configuration = new Configuration();
        $configuration->setMiddlewares($middlewares);

        return DriverManager::getConnection(
            ['driver' => 'pdo_mysql', 'serverVersion' => $serverVersion],
            $configuration,
        )->getDatabasePlatform();
    }
}
