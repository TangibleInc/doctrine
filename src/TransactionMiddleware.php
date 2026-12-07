<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use League\Tactician\Middleware;

/**
 * Tactician middleware: runs a command in one transaction on a plugin's
 * EntityManager, if the command carries the marker interface the plugin
 * names (in Tangible DDD, ITransactionalCommand).
 *
 * When the command throws, a domain refusal included, wrapInTransaction()
 * rolls back and closes the EntityManager: the failed unit of work ends. But
 * every repository of the plugin shares that EntityManager for the whole PHP
 * process, and some processes run many commands in a row (an outbox relay's
 * batch, a listener looping over steps), so the next command gets a fresh
 * one, as a queue worker resets its manager after a failed message.
 *
 * Returns nothing, transactional or not: a command's result is not passed on
 * (a write is read back with a query).
 *
 * Tactician is an optional dependency of this package (composer "suggest"):
 * only a command bus loads this class. The marker is passed by name, so the
 * package does not depend on Tangible DDD either.
 */
final class TransactionMiddleware implements Middleware {
    /**
     * @param string $plugin_slug whose EntityManager runs the transaction
     * @param string $transactional_marker the interface a command implements to
     *                                     run in a transaction
     */
    public function __construct(
        private readonly string $plugin_slug,
        private readonly string $transactional_marker,
    ) {
    }

    public function execute(object $command, callable $next): void {
        if (!is_a($command, $this->transactional_marker)) {
            $next($command);

            return;
        }

        try {
            EntityManagerFactory::getInstanceForPlugin($this->plugin_slug)
                ->wrapInTransaction(static fn () => $next($command));
        } catch (\Throwable $e) {
            EntityManagerFactory::reopenIfClosed($this->plugin_slug);

            throw $e;
        }
    }
}
