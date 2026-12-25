<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Middleware as MiddlewareInterface;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as StatementInterface;

/**
 * Logs every Doctrine query to $wpdb->queries, where Query Monitor and other
 * debugging plugins read WordPress's own queries. Active while SAVEQUERIES is
 * on (EntityManagerFactory adds it then).
 *
 * Each entry names the code that ran the query, not Doctrine or this logger:
 * as a caller chain in WordPress's format, and, when Query Monitor's db.php
 * drop-in is active, as a Query Monitor trace, so its callers and components
 * views group Doctrine queries with the plugin code that made them.
 */
class WordPressQueryLogger implements MiddlewareInterface {
    // The driver and connection extend DBAL's abstract middlewares so that the server
    // version properly reaches DBAL..
    public function wrap(DriverInterface $driver): AbstractDriverMiddleware {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): AbstractConnectionMiddleware {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function __construct(private readonly ConnectionInterface $connection) {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): StatementInterface {
                        return new class($this->connection->prepare($sql), $sql) extends AbstractStatementMiddleware {
                            public function __construct(StatementInterface $statement, private readonly string $sql) {
                                parent::__construct($statement);
                            }

                            public function execute($params = null): Result {
                                return WordPressQueryLogger::timed($this->sql, fn () => parent::execute($params));
                            }
                        };
                    }

                    public function query(string $sql): Result {
                        return WordPressQueryLogger::timed($sql, fn () => $this->connection->query($sql));
                    }

                    public function exec(string $sql): int {
                        return WordPressQueryLogger::timed($sql, fn () => $this->connection->exec($sql));
                    }
                };
            }
        };
    }

    /**
     * Run a query and log it, failed or not.
     *
     * @internal called by the wrappers above
     *
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public static function timed(string $sql, callable $run): mixed {
        $start = microtime(true);
        try {
            $result = $run();
        } catch (\Throwable $e) {
            self::record($sql, $start, $e);

            throw $e;
        }
        self::record($sql, $start, null);

        return $result;
    }

    private static function record(string $sql, float $start, ?\Throwable $error): void {
        global $wpdb;

        if (!\defined('SAVEQUERIES') || !SAVEQUERIES || !\is_object($wpdb)) {
            return;
        }

        $elapsed = microtime(true) - $start;
        // With arguments, as wp_debug_backtrace_summary() takes it: an
        // include frame names the included file only in its arguments.
        $callers = self::callers(debug_backtrace(0));

        $data = ['source' => 'doctrine'];
        if ($error !== null) {
            $data['error'] = $error->getMessage();
        }
        if (\function_exists('apply_filters')) {
            $data = apply_filters('log_query_custom_data', $data, $sql, $elapsed, $callers, $start);
        }

        // The layout $wpdb->log_query() writes: query, time, callers, start, data.
        $entry = [$sql, $elapsed, $callers, $start, $data];

        // Query Monitor's drop-in gives every $wpdb row a trace. Add one only
        // alongside it: Query Monitor carries the last trace it saw over to
        // later rows that have none, so a trace here without the drop-in would
        // misattribute the $wpdb queries that follow.
        if (self::queryMonitorDropInActive($wpdb)) {
            $backtrace = self::queryMonitorTraceClass();
            $entry['trace'] = new $backtrace([
                'ignore_namespace' => ['Doctrine' => true],
                'ignore_class' => [self::class => true],
            ]);
        }

        if (!\is_array($wpdb->queries)) {
            $wpdb->queries = [];
        }
        $wpdb->queries[] = $entry;
    }

    // Query Monitor is an optional plugin, so its classes are named by string.
    private static function queryMonitorDropInActive(object $wpdb): bool {
        return is_a($wpdb, 'QM_DB') && class_exists(self::queryMonitorTraceClass(), false);
    }

    private static function queryMonitorTraceClass(): string {
        return 'QM_Backtrace';
    }

    /**
     * The calling code as wp_debug_backtrace_summary() writes it, outermost
     * call first: "require('wp-blog-header.php'), WP->main, Foo->bar". Frames
     * inside Doctrine, the DBAL middlewares (their classes extend or implement
     * Doctrine's) and this logger are left out.
     *
     * @param list<array{function: string, class?: string, type?: string, args?: list<mixed>}> $frames innermost first
     *
     * @internal public for tests
     */
    public static function callers(array $frames): string {
        $calls = [];
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? null;
            if ($class !== null && (str_starts_with($class, 'Doctrine\\') || $class === self::class)) {
                continue;
            }

            if ($class !== null) {
                $calls[] = $class.($frame['type'] ?? '->').$frame['function'];
            } elseif (\in_array($frame['function'], ['include', 'include_once', 'require', 'require_once'], true)) {
                $calls[] = $frame['function']."('".self::relativePath((string) ($frame['args'][0] ?? ''))."')";
            } else {
                $calls[] = $frame['function'];
            }
        }

        return implode(', ', array_reverse($calls));
    }

    private static function relativePath(string $file): string {
        $file = str_replace('\\', '/', $file);
        if (\defined('ABSPATH')) {
            $root = str_replace('\\', '/', (string) ABSPATH);
            if ($root !== '' && str_starts_with($file, $root)) {
                return substr($file, \strlen($root));
            }
        }

        return basename($file);
    }
}
