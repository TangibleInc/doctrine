<?php

declare(strict_types=1);

/**
 * Stand-ins for the parts of WordPress and Query Monitor the query logger
 * checks for: wpdb, Query Monitor's db.php drop-in class, and its trace.
 * Loaded only by tests that run in a separate process.
 */
class wpdb {
    /** @var list<array<int|string, mixed>> */
    public $queries = [];
}

class QM_DB extends wpdb {
}

class QM_Backtrace {
    /** @param array<string, mixed> $args */
    public function __construct(public array $args = []) {
    }
}
