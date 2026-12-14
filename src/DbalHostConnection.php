<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use TangibleDDD\Runtime\IHostConnection;
use TangibleDDD\Runtime\NestedTransactionRejected;

/**
 * Tangible DDD's IHostConnection over a Doctrine DBAL connection: the
 * connection a plugin's own repositories write through. A plugin's DDD config
 * returns one from IProvidesHostConnection::host_connection(), and the
 * framework's outbox then writes on it, so an integration event commits and
 * rolls back with the command that raised it.
 *
 * - Lazy: the connection comes from a closure, resolved per call, so a config
 *   built at plugin bootstrap never opens a connection (or builds an
 *   EntityManager) by asking for this adapter.
 * - Transactions go through DBAL's own API, never the native handle, so the
 *   nesting level TransactionMiddleware and savepoints rely on stays right.
 *   begin() inside an open transaction is refused, as the contract requires:
 *   a savepoint here would let claim() run inside a command's transaction.
 * - Parameters: a list binds `?`, a string-keyed map binds `:name` (with or
 *   without the colon). int and bool bind as integers, so `LIMIT ?` works
 *   under emulated prepares; null as NULL; everything else as a string.
 * - Duplicate keys: DBAL's UniqueConstraintViolationException anywhere in the
 *   chain, which MySQL raises for a unique-key violation (1062) only, never
 *   for a foreign-key or NOT NULL violation.
 *
 * Tangible DDD is an optional dependency of this package (composer
 * "suggest"): only a plugin built on it loads this class.
 */
final class DbalHostConnection implements IHostConnection {
    /** @var \Closure(): Connection */
    private \Closure $connection;

    /**
     * @param \Closure(): Connection $connection returns the plugin's
     *                                           connection when first used
     */
    public function __construct(\Closure $connection) {
        $this->connection = $connection;
    }

    public function execute(string $sql, array $params = []): int {
        [$values, $types] = $this->bind($params);

        return (int) $this->db()->executeStatement($sql, $values, $types);
    }

    public function fetch_all(string $sql, array $params = []): array {
        [$values, $types] = $this->bind($params);

        return array_values($this->db()->fetchAllAssociative($sql, $values, $types));
    }

    public function fetch_one(string $sql, array $params = []): ?array {
        [$values, $types] = $this->bind($params);
        $row = $this->db()->fetchAssociative($sql, $values, $types);

        return $row === false ? null : $row;
    }

    public function last_insert_id(): string {
        return (string) $this->db()->lastInsertId();
    }

    public function begin(): void {
        $db = $this->db();
        if ($db->isTransactionActive()) {
            throw new NestedTransactionRejected('A transaction is already open on this connection; begin() does not nest.');
        }
        $db->beginTransaction();
    }

    public function commit(): void {
        $this->db()->commit();
    }

    public function rollback(): void {
        $this->db()->rollBack();
    }

    public function in_transaction(): bool {
        return $this->db()->isTransactionActive();
    }

    public function is_duplicate_key(\Throwable $e): bool {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof UniqueConstraintViolationException) {
                return true;
            }
        }

        return false;
    }

    private function db(): Connection {
        return ($this->connection)();
    }

    /**
     * @param array<int|string, mixed> $params
     *
     * @return array{0: array<int|string, mixed>, 1: array<int|string, ParameterType|int>}
     */
    private function bind(array $params): array {
        $values = [];
        $types = [];
        foreach ($params as $key => $value) {
            $key = \is_string($key) ? ltrim($key, ':') : $key;
            [$values[$key], $types[$key]] = match (true) {
                $value === null => [null, ParameterType::NULL],
                \is_int($value) || \is_bool($value) => [(int) $value, ParameterType::INTEGER],
                \is_string($value) || \is_float($value) => [(string) $value, ParameterType::STRING],
                default => throw new \InvalidArgumentException('Cannot bind a value of type '.get_debug_type($value).'.'),
            };
        }

        return [$values, $types];
    }
}
