<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\EntityManagerFactory;
use Tangible\Doctrine\TransactionMiddleware;

/**
 * Only commands carrying the plugin's marker run in a transaction; the
 * rest pass straight through without an EntityManager. The transactional
 * path, and the reset after a failed command, are exercised against MariaDB
 * by the LMS's DoctrineTransactionMiddlewareTest.
 */
final class TransactionMiddlewareTest extends TestCase {
    protected function tearDown(): void {
        EntityManagerFactory::reset();
    }

    public function testACommandWithoutTheMarkerRunsWithoutATransaction(): void {
        $middleware = new TransactionMiddleware('tngtest_none', \Countable::class);
        $ran = false;

        $middleware->execute(new \stdClass(), static function () use (&$ran): void {
            $ran = true;
        });

        $this->assertTrue($ran);
        $this->assertSame([], (new \ReflectionClass(EntityManagerFactory::class))->getStaticPropertyValue('instances'), 'no EntityManager was built');
    }

    public function testAnErrorFromAnUnmarkedCommandReachesTheCaller(): void {
        $middleware = new TransactionMiddleware('tngtest_none', \Countable::class);

        $this->expectException(\DomainException::class);
        $middleware->execute(new \stdClass(), static function (): void {
            throw new \DomainException('refused');
        });
    }
}
