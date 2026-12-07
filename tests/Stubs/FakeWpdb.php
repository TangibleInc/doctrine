<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests\Stubs;

/**
 * The slice of wpdb the migration hooks use: the table prefix, the upgrade
 * lock (GET_LOCK / RELEASE_LOCK) and a fresh read of the stored version.
 * Records every query so tests can see what was asked.
 */
final class FakeWpdb {
    public string $prefix = 'wp_';

    public string $options = 'wp_options';

    /** @var list<string> */
    public array $queries = [];

    /** Whether GET_LOCK succeeds: false stands for another request holding it. */
    public bool $lock_free = true;

    /** The version option's row in the database, as another request may have left it. */
    public ?string $stored_version = null;

    public function prepare(string $query, mixed ...$args): string {
        return vsprintf(str_replace('%s', "'%s'", $query), array_map(static fn (mixed $arg): string => addslashes((string) $arg), $args));
    }

    private ?\PDO $lock_server = null;

    /** Send the lock queries to a real server instead of answering them here. */
    public function forward_locks_to(\PDO $pdo): void {
        $this->lock_server = $pdo;
    }

    public function get_var(string $query): ?string {
        $this->queries[] = $query;

        if ($this->lock_server !== null && str_contains($query, '_LOCK(')) {
            $value = $this->lock_server->query($query)->fetchColumn();

            return $value === null || $value === false ? null : (string) $value;
        }

        return match (true) {
            str_contains($query, 'GET_LOCK(') => $this->lock_free ? '1' : '0',
            str_contains($query, 'RELEASE_LOCK(') => '1',
            str_contains($query, 'option_value') => $this->stored_version,
            default => null,
        };
    }

    public function took_the_lock(): bool {
        return $this->asked('GET_LOCK(');
    }

    public function released_the_lock(): bool {
        return $this->asked('RELEASE_LOCK(');
    }

    private function asked(string $fragment): bool {
        foreach ($this->queries as $query) {
            if (str_contains($query, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
