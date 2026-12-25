<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware as MiddlewareInterface;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as StatementInterface;

/**
 * DBAL middleware that rewrites SQL table references from bare plugin prefix
 * to the full WordPress-prefixed table names.
 *
 * Migration diffs are generated against the CLI database (bare prefix, e.g.
 * `tangible_lms_`), but in WordPress the tables have the WP prefix prepended
 * (e.g. `wp_tangible_lms_`). This middleware transparently rewrites all SQL
 * so that migrations work in both environments without manual edits.
 */
class TablePrefixMiddleware implements MiddlewareInterface {
    private string $pattern;

    /**
     * @param string $barePrefix The plugin-only prefix (e.g. "tangible_lms_")
     * @param string $fullPrefix The full prefix including WP prefix (e.g. "wp_tangible_lms_")
     */
    public function __construct(
        private string $barePrefix,
        private string $fullPrefix,
    ) {
        // Build a regex that matches the bare prefix only when NOT already
        // preceded by the WP part. e.g. for wp_tangible_lms_, the WP part is "wp_".
        $wpPart = substr($this->fullPrefix, 0, \strlen($this->fullPrefix) - \strlen($this->barePrefix));
        $this->pattern = '/(?<!'.preg_quote($wpPart, '/').')'.preg_quote($this->barePrefix, '/').'/';
    }

    public function wrap(DriverInterface $driver): DriverInterface {
        if ($this->barePrefix === $this->fullPrefix) {
            return $driver;
        }

        return new TablePrefixDriver($driver, $this->pattern, $this->fullPrefix);
    }
}

/**
 * @internal
 */
class TablePrefixDriver extends AbstractDriverMiddleware {
    public function __construct(
        private DriverInterface $driver,
        private string $pattern,
        private string $fullPrefix,
    ) {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): ConnectionInterface {
        return new TablePrefixConnection(
            $this->driver->connect($params),
            $this->pattern,
            $this->fullPrefix,
        );
    }
}

/**
 * @internal
 */
class TablePrefixConnection extends AbstractConnectionMiddleware {
    public function __construct(
        private ConnectionInterface $connection,
        private string $pattern,
        private string $fullPrefix,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): StatementInterface {
        return $this->connection->prepare($this->rewrite($sql));
    }

    public function query(string $sql): Result {
        return $this->connection->query($this->rewrite($sql));
    }

    public function exec(string $sql): int {
        return $this->connection->exec($this->rewrite($sql));
    }

    private function rewrite(string $sql): string {
        return preg_replace($this->pattern, $this->fullPrefix, $sql);
    }
}
