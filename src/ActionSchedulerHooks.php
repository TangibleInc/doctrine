<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

/**
 * Starts every Action Scheduler action with empty identity maps, so an action
 * reads the rows as they are now rather than as an earlier action in the same
 * batch left them. See EntityManagerFactory::clearInstances().
 */
final class ActionSchedulerHooks {
    /**
     * Each Doctrine-using plugin calls this; with two registered, the maps
     * are cleared twice, which is harmless.
     */
    public static function register(): void {
        add_action('action_scheduler_before_execute', static function (): void {
            EntityManagerFactory::clearInstances();
        }, 1);
    }
}
