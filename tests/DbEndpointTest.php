<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\EntityManagerFactory;

/**
 * WordPress DB_HOST notation → pdo_mysql endpoint.
 *
 * WordPress accepts DB_HOST as "host", "host:port", "host:/path/to/socket",
 * "host:port:/socket", "[ipv6]:port" and a bare IPv6 literal, and its mysqli
 * layer also honours `mysqli.default_port`. pdo_mysql does none of that:
 * handed the raw constant, every non-3306 host (managed hosts, Local by
 * Flywheel) fails to connect while WordPress itself works. With WordPress
 * loaded the split is `$wpdb->parse_db_host()`; the fallback parser covers
 * the CLI, and these rows pin both to the same answers (the first rows mirror
 * the contract suite that shipped the fix in TangibleInc/membersync#61).
 */
final class DbEndpointTest extends TestCase {
    protected function tearDown(): void {
        unset($GLOBALS['wpdb']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array{host: string, port: ?int, unix_socket: ?string}}>
     */
    public static function endpoints(): iterable {
        yield 'bare host: no port, no socket' => ['db.example.com', '', ['host' => 'db.example.com', 'port' => null, 'unix_socket' => null]];
        yield 'host:port splits and casts' => ['localhost:10095', '', ['host' => 'localhost', 'port' => 10095, 'unix_socket' => null]];
        yield 'host:socket goes to unix_socket, not port' => ['localhost:/var/mysql/mysqld.sock', '', ['host' => 'localhost', 'port' => null, 'unix_socket' => '/var/mysql/mysqld.sock']];
        yield 'host:port:/socket keeps all three' => ['localhost:3307:/tmp/x.sock', '', ['host' => 'localhost', 'port' => 3307, 'unix_socket' => '/tmp/x.sock']];
        yield 'bare host falls back to the configured default port' => ['localhost', '3307', ['host' => 'localhost', 'port' => 3307, 'unix_socket' => null]];
        yield 'an explicit port beats the default port' => ['localhost:3311', '10108', ['host' => 'localhost', 'port' => 3311, 'unix_socket' => null]];
        yield 'an explicit socket beats the default port' => ['localhost:/tmp/x.sock', '10108', ['host' => 'localhost', 'port' => null, 'unix_socket' => '/tmp/x.sock']];
        yield 'bracketed IPv6 with port: brackets stripped, address whole' => ['[::1]:3306', '', ['host' => '::1', 'port' => 3306, 'unix_socket' => null]];
        yield 'bracketed IPv6 with a longer address' => ['[2001:db8::1]:3307', '', ['host' => '2001:db8::1', 'port' => 3307, 'unix_socket' => null]];
        yield 'bracketed IPv6 with socket' => ['[::1]:/var/run/mysqld/mysqld.sock', '', ['host' => '::1', 'port' => null, 'unix_socket' => '/var/run/mysqld/mysqld.sock']];
        yield 'bracketed IPv6 with port and socket' => ['[::1]:3307:/var/run/mysqld/mysqld.sock', '', ['host' => '::1', 'port' => 3307, 'unix_socket' => '/var/run/mysqld/mysqld.sock']];
        yield 'bare IPv6 literal is never split as host:port' => ['fe80::1', '', ['host' => 'fe80::1', 'port' => null, 'unix_socket' => null]];
        yield 'bare IPv6 literal still takes the default port' => ['2001:db8::1', '10108', ['host' => '2001:db8::1', 'port' => 10108, 'unix_socket' => null]];
        yield 'bracketed IPv6 without port takes the default port' => ['[::1]', '3307', ['host' => '::1', 'port' => 3307, 'unix_socket' => null]];
        yield 'empty host defaults to localhost' => ['', '', ['host' => 'localhost', 'port' => null, 'unix_socket' => null]];
        yield 'leading colon: localhost with that port' => [':10095', '', ['host' => 'localhost', 'port' => 10095, 'unix_socket' => null]];
        yield 'trailing colon invents nothing' => ['localhost:', '', ['host' => 'localhost', 'port' => null, 'unix_socket' => null]];
        yield 'garbage default port is ignored' => ['localhost', 'not-a-port', ['host' => 'localhost', 'port' => null, 'unix_socket' => null]];
        yield 'zero default port is ignored' => ['localhost', '0', ['host' => 'localhost', 'port' => null, 'unix_socket' => null]];
    }

    /**
     * @dataProvider endpoints
     *
     * @param array{host: string, port: ?int, unix_socket: ?string} $expected
     */
    public function testFallbackParserResolvesWordPressNotation(string $dbHost, string $iniDefaultPort, array $expected): void {
        self::assertSame($expected, EntityManagerFactory::resolveDbEndpoint($dbHost, $iniDefaultPort));
    }

    /**
     * The same rows through a wpdb whose parse_db_host() is a verbatim copy of
     * WordPress core's. Pins the fallback parser to WordPress's reading.
     *
     * @dataProvider endpoints
     *
     * @param array{host: string, port: ?int, unix_socket: ?string} $expected
     */
    public function testWordPressParserGivesTheSameAnswers(string $dbHost, string $iniDefaultPort, array $expected): void {
        $GLOBALS['wpdb'] = new class {
            /** wpdb::parse_db_host(), WordPress 6.x, absint() inlined. */
            public function parse_db_host(string $host): array|false {
                $socket = null;
                $is_ipv6 = false;

                $socket_pos = strpos($host, ':/');
                if ($socket_pos !== false) {
                    $socket = substr($host, $socket_pos + 1);
                    $host = substr($host, 0, $socket_pos);
                }

                if (substr_count($host, ':') > 1) {
                    $pattern = '#^(?:\[)?(?P<host>[0-9a-fA-F:]+)(?:\]:(?P<port>[\d]+))?#';
                    $is_ipv6 = true;
                } else {
                    $pattern = '#^(?P<host>[^:/]*)(?::(?P<port>[\d]+))?#';
                }

                $matches = [];
                if (preg_match($pattern, $host, $matches) !== 1) {
                    return false;
                }

                $host = !empty($matches['host']) ? $matches['host'] : '';
                $port = !empty($matches['port']) ? abs((int) $matches['port']) : null;

                return [$host, $port, $socket, $is_ipv6];
            }
        };

        self::assertSame($expected, EntityManagerFactory::resolveDbEndpoint($dbHost, $iniDefaultPort));
    }

    public function testWordPressParserIsPreferredWhenPresent(): void {
        $GLOBALS['wpdb'] = new class {
            public function parse_db_host(string $host): array {
                return ['from-wpdb', 4242, null, false];
            }
        };

        self::assertSame(
            ['host' => 'from-wpdb', 'port' => 4242, 'unix_socket' => null],
            EntityManagerFactory::resolveDbEndpoint('ignored:1'),
        );
    }

    public function testFallsBackWhenWordPressCannotParse(): void {
        $GLOBALS['wpdb'] = new class {
            public function parse_db_host(string $host): false {
                return false;
            }
        };

        self::assertSame(
            ['host' => 'localhost', 'port' => 10095, 'unix_socket' => null],
            EntityManagerFactory::resolveDbEndpoint('localhost:10095'),
        );
    }
}
