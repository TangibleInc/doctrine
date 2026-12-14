<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\DBAL\Exception\DeadlockException;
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
 * A command that loses a deadlock is run again, up to $max_attempts in all:
 * MySQL has already rolled the whole transaction back, and the fresh
 * EntityManager reloads what the command reads. Only a transaction this
 * middleware opened is retried. Inside someone else's, the deadlock has
 * rolled their work back too, so only they can start over. A lock wait
 * timeout is not retried: it has already cost the request a full
 * innodb_lock_wait_timeout. What a retried command did outside the database
 * (a WordPress listener on one of its domain events) happens again.
 *
 * Returns nothing, transactional or not: a command's result is not passed on
 * (a write is read back with a query).
 *
 * Tactician is an optional dependency of this package (composer "suggest"):
 * only a command bus loads this class. The marker is passed by name, so the
 * package does not depend on Tangible DDD either.
 */
final class TransactionMiddleware implements Middleware {
    /** @var \Closure(int): void */
    private readonly \Closure $pause;

    /**
     * @param string $plugin_slug whose EntityManager runs the transaction
     * @param string $transactional_marker the interface a command implements to
     *                                     run in a transaction
     * @param int $max_attempts runs of a command that keeps losing deadlocks
     * @param \Closure(int): void|null $pause waits before the next run, given the number of
     *                                        the attempt that failed; by default a few
     *                                        randomized milliseconds, so the two sides of a
     *                                        deadlock do not collide again
     */
    public function __construct(
        private readonly string $plugin_slug,
        private readonly string $transactional_marker,
        private readonly int $max_attempts = 3,
        ?\Closure $pause = null,
    ) {
        $this->pause = $pause ?? static function (int $attempt): void {
            usleep(random_int(10_000, 50_000) * $attempt);
        };
    }

    public function execute(object $command, callable $next): void {
        if (!is_a($command, $this->transactional_marker)) {
            $next($command);

            return;
        }

        for ($attempt = 1;; ++$attempt) {
            $em = EntityManagerFactory::getInstanceForPlugin($this->plugin_slug);
            $outermost = $em->getConnection()->getTransactionNestingLevel() === 0;

            try {
                $em->wrapInTransaction(static fn () => $next($command));

                return;
            } catch (\Throwable $e) {
                EntityManagerFactory::reopenIfClosed($this->plugin_slug);

                if (!$e instanceof DeadlockException || !$outermost || $attempt >= $this->max_attempts) {
                    throw $e;
                }

                ($this->pause)($attempt);
            }
        }
    }
}
