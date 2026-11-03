<?php

declare(strict_types=1);

/**
 * Recording stand-ins for the handful of WordPress functions the migration
 * hooks call. Declared only when WordPress is not loaded, so the suite can
 * also run inside a WordPress bootstrap.
 */

use Tangible\Doctrine\Tests\Stubs\WordPress;

if (!function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void {
        WordPress::$actions[$hook][] = $callback;
    }
}

if (!function_exists('register_activation_hook')) {
    function register_activation_hook(string $file, callable $callback): void {
        WordPress::$activationHooks[$file] = $callback;
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        if (isset(WordPress::$filters[$hook])) {
            return (WordPress::$filters[$hook])($value, ...$args);
        }

        return $value;
    }
}

if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed {
        return WordPress::$options[$name] ?? $default;
    }
}

if (!function_exists('update_option')) {
    function update_option(string $name, mixed $value, mixed $autoload = null): bool {
        WordPress::$options[$name] = $value;

        return true;
    }
}
