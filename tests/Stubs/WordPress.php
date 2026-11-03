<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests\Stubs;

/**
 * Records what the WordPress function stand-ins in wordpress-functions.php
 * were called with, so a test can replay hooks and inspect options.
 */
final class WordPress {
    /** @var array<string, list<callable>> */
    public static array $actions = [];

    /** @var array<string, callable> */
    public static array $activationHooks = [];

    /** @var array<string, callable> */
    public static array $filters = [];

    /** @var array<string, mixed> */
    public static array $options = [];

    public static function reset(): void {
        self::$actions = [];
        self::$activationHooks = [];
        self::$filters = [];
        self::$options = [];
    }
}
