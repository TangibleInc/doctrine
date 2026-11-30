<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\ServerInfoAwareConnection;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\VersionAwarePlatformDriver;
use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\Tests\Stubs\WordPress;
use Tangible\Doctrine\WordPressQueryLogger;

/**
 * Doctrine's queries in $wpdb->queries, for Query Monitor.
 *
 * The logger once lived in a src/Database folder and found the calling code
 * by skipping frames whose path contained "src/Database". When it moved into
 * this package that path no longer matched its own file, so every Doctrine
 * query named the logger as its caller and Query Monitor's callers and
 * components views lumped them all together. Callers are now told apart by
 * class, not by path.
 */
final class WordPressQueryLoggerTest extends TestCase {
    protected function setUp(): void {
        if (!\defined('SAVEQUERIES')) {
            \define('SAVEQUERIES', true);
        }
        $GLOBALS['wpdb'] = (object) ['queries' => []];
        WordPress::reset();
    }

    protected function tearDown(): void {
        unset($GLOBALS['wpdb']);
        WordPress::reset();
    }

    public function testAPreparedQueryNamesTheCodeThatRanIt(): void {
        $this->runPrepared($this->connection(), 'SELECT id FROM t WHERE x = ?');

        $entry = $this->onlyEntry();
        self::assertSame('SELECT id FROM t WHERE x = ?', $entry[0]);
        self::assertIsFloat($entry[1]);
        self::assertStringEndsWith(self::class.'->runPrepared', $entry[2]);
        self::assertStringNotContainsString('Doctrine\\DBAL', $entry[2]);
        self::assertStringNotContainsString(WordPressQueryLogger::class, $entry[2]);
        self::assertIsFloat($entry[3]);
        self::assertSame(['source' => 'doctrine'], $entry[4]);
    }

    public function testDirectQueriesAndStatementsAreLoggedToo(): void {
        $connection = $this->connection();
        $connection->query('SELECT 1');
        $connection->exec('DELETE FROM t');

        $queries = $GLOBALS['wpdb']->queries;
        self::assertSame(['SELECT 1', 'DELETE FROM t'], array_column($queries, 0));
        self::assertStringEndsWith(self::class.'->testDirectQueriesAndStatementsAreLoggedToo', $queries[0][2]);
        self::assertStringEndsWith(self::class.'->testDirectQueriesAndStatementsAreLoggedToo', $queries[1][2]);
    }

    public function testAFailedQueryIsLoggedWithItsErrorAndStillThrows(): void {
        $connection = $this->connection(new \RuntimeException('Table t does not exist'));

        try {
            $connection->query('SELECT * FROM t');
            self::fail('The driver\'s exception must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('Table t does not exist', $e->getMessage());
        }

        self::assertSame(['source' => 'doctrine', 'error' => 'Table t does not exist'], $this->onlyEntry()[4]);
    }

    public function testTheCustomDataPassesThroughWordPressFilter(): void {
        WordPress::$filters['log_query_custom_data'] = static fn (array $data, string $sql): array => $data + ['seen' => $sql];

        $this->connection()->query('SELECT 1');

        self::assertSame(['source' => 'doctrine', 'seen' => 'SELECT 1'], $this->onlyEntry()[4]);
    }

    public function testNothingIsLoggedOutsideWordPress(): void {
        unset($GLOBALS['wpdb']);

        $result = $this->connection()->query('SELECT 1');

        self::assertInstanceOf(Result::class, $result);
    }

    /**
     * DBAL asks a server-info-aware connection for the server version, and
     * the table prefix middleware beneath this one cannot answer: claiming
     * the capability fataled every request with SAVEQUERIES on.
     */
    public function testTheWrappersClaimNoCapabilityTheConnectionBeneathMayLack(): void {
        $driver = (new WordPressQueryLogger())->wrap($this->createMock(Driver::class));

        self::assertNotInstanceOf(VersionAwarePlatformDriver::class, $driver);
        self::assertNotInstanceOf(ServerInfoAwareConnection::class, $this->connection());
    }

    public function testCallersReadLikeWordPressSummaries(): void {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/var/www/html/');
        }

        // Innermost first, as debug_backtrace() returns them.
        $frames = [
            ['function' => 'record', 'class' => WordPressQueryLogger::class, 'type' => '::'],
            ['function' => 'execute', 'class' => 'Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware@anonymous', 'type' => '->'],
            ['function' => 'load', 'class' => 'Doctrine\ORM\Persisters\Entity\BasicEntityPersister', 'type' => '->'],
            ['function' => 'find_active', 'class' => 'Tangible\LMS\Infrastructure\Persistence\Doctrine\EnrollmentRepository', 'type' => '->'],
            ['function' => '{closure}'],
            ['function' => 'do_action'],
            ['function' => 'require_once', 'args' => ['/var/www/html/wp-admin/admin.php']],
        ];

        self::assertSame(
            "require_once('wp-admin/admin.php'), do_action, {closure}, Tangible\\LMS\\Infrastructure\\Persistence\\Doctrine\\EnrollmentRepository->find_active",
            WordPressQueryLogger::callers($frames),
        );
    }

    /**
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testWithQueryMonitorsDropInEachQueryCarriesATraceThatSkipsDoctrine(): void {
        require __DIR__.'/Stubs/query-monitor.php';
        $GLOBALS['wpdb'] = new \QM_DB();

        $this->connection()->query('SELECT 1');

        $trace = $this->onlyEntry()['trace'] ?? null;
        self::assertInstanceOf(\QM_Backtrace::class, $trace);
        self::assertSame(['Doctrine' => true], $trace->args['ignore_namespace']);
        self::assertSame([WordPressQueryLogger::class => true], $trace->args['ignore_class']);
    }

    /**
     * Query Monitor carries a row's trace over to later rows without one, so
     * a trace without the drop-in would misattribute $wpdb's own queries.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testWithoutTheDropInNoTraceIsAdded(): void {
        require __DIR__.'/Stubs/query-monitor.php';
        $GLOBALS['wpdb'] = new \wpdb();

        $this->connection()->query('SELECT 1');

        self::assertArrayNotHasKey('trace', $this->onlyEntry());
    }

    private function runPrepared(Connection $connection, string $sql): void {
        $connection->prepare($sql)->execute([1]);
    }

    /** @return array<int|string, mixed> */
    private function onlyEntry(): array {
        self::assertCount(1, $GLOBALS['wpdb']->queries);

        return $GLOBALS['wpdb']->queries[0];
    }

    /** A connection through the logger to a driver that answers every query, or fails with $failure. */
    private function connection(?\Throwable $failure = null): Connection {
        $result = $this->createMock(Result::class);
        $statement = $this->createMock(Statement::class);
        $inner = $this->createMock(Connection::class);
        if ($failure !== null) {
            $statement->method('execute')->willThrowException($failure);
            $inner->method('query')->willThrowException($failure);
            $inner->method('exec')->willThrowException($failure);
        } else {
            $statement->method('execute')->willReturn($result);
            $inner->method('query')->willReturn($result);
            $inner->method('exec')->willReturn(1);
        }
        $inner->method('prepare')->willReturn($statement);

        $driver = $this->createMock(Driver::class);
        $driver->method('connect')->willReturn($inner);

        return (new WordPressQueryLogger())->wrap($driver)->connect([]);
    }
}
