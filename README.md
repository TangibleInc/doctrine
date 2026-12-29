# tangible/doctrine

Doctrine ORM for WordPress plugins: one EntityManager per plugin, WordPress's database and table prefix, migrations run on activation and updates, and a metadata cache that never serves another release's or site's entries.

## A plugin's Doctrine identity

A plugin states what it is once, in a `doctrine.php` at its root that returns an array:

```php
<?php

return [
    'plugin_slug' => 'tangible_lms',
    'entity_paths' => [__DIR__.'/src/Infrastructure/Persistence/Doctrine/Entity'],
    'proxy_dir' => __DIR__.'/var/doctrine/proxies',        // optional
    'excluded_tables' => require __DIR__.'/ddd-tables.php', // optional, default []
    // 'mapping_type' => 'attribute',                       // optional: attribute (default) or xml
];
```

`plugin_slug` and `entity_paths` are required. Any other key is rejected, connection settings included: those belong to a context (below), never to the identity.

## At runtime

Register the plugin where it registers its migration hooks. On the activation request the plugin file loads after `plugins_loaded` has fired, so registration and hooks have to happen in the same call:

```php
use Tangible\Doctrine\DoctrinePlugin;

$register = static function () use ($initializers): void {
    DoctrinePlugin::register(require __DIR__.'/doctrine.php', TANGIBLE_LMS_VERSION)
        ->registerMigrationHooks(__FILE__, __DIR__.'/migrations.php', $initializers);
};

if (did_action('plugins_loaded')) {
    $register();
} else {
    add_action('plugins_loaded', $register, 0);
}
```

The version keys the metadata cache and the migration hooks. Then, anywhere:

```php
DoctrinePlugin::get('tangible_lms')->entityManager();
```

Resolve the EntityManager per use and don't keep it: a failed command closes it and it is replaced (`reopenIfClosed()`), and an evicted one is rebuilt (`reset()`). The site's table prefix is read from `$wpdb` when the EntityManager is built.

### In a Symfony container

Inject the plugin, not the EntityManager:

```yaml
services:
  Tangible\Doctrine\DoctrinePlugin:
    factory: ['Tangible\Doctrine\DoctrinePlugin', 'get']
    arguments: ['tangible_lms']

  _instanceof:
    Tangible\Doctrine\IDoctrineAware:
      calls:
        - ['set_doctrine', ['@Tangible\Doctrine\DoctrinePlugin']]

  Tangible\Doctrine\TransactionMiddleware:
    arguments:
      - '@Tangible\Doctrine\DoctrinePlugin'
      - 'TangibleDDD\Application\Commands\ITransactionalCommand'
```

The factory runs when the service is first used, so a compiled container records the call and runs nothing.

## In tools and tests

The same identity, another way to reach the database:

```php
$em = DoctrinePlugin::fromFile(__DIR__.'/../doctrine.php')
    ->withContext([
        'connection' => ['driver' => 'pdo_mysql', 'host' => 'db', 'dbname' => 'wordpress_dev', 'user' => 'root', 'password' => ''],
        'dev_mode' => true,
    ])
    ->entityManager();
```

A context takes `connection` (DBAL parameters), `server_version`, `table_prefix`, `dev_mode`, `cache_version` and `auto_create_database`, all optional. `withContext()` returns a new object and leaves the original alone. A plugin from `fromFile()` is not registered: its EntityManager is its own and never the one the runtime hands out.

`server_version` (for example `'8.0.36'` or `$wpdb->db_server_info()`) lets DBAL pick the platform without connecting, which keeps tests that load metadata but never query database-free.

`auto_create_database` defaults to on in dev mode (the CLI, or `WP_DEBUG`). A registered plugin never creates its database: at runtime it's WordPress's and already exists, so a 0.1 guard like `'auto_create_database' => false` is no longer needed. A tool or test that wants its database created asks for it in its context.

Test suites that build repositories without the container name the plugin they fall back to:

```php
DoctrinePlugin::useAsDefault($plugin);
```

`EntityManagerFactory::reset()` forgets it, with every registration.

## Moving from 0.1

0.2 keeps every 0.1 call working. The old ones report a deprecation through `doctrine/deprecations`, which stays silent unless the application turns it on. 0.3 removes them.

| 0.1                                                                                               | 0.2                                                                                    |
| ------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------- |
| `EntityManagerFactory::registerConfig($config)` on `plugins_loaded`                               | `DoctrinePlugin::register(require 'doctrine.php', $version)`                           |
| `register_migration_hooks($file, $slug, $version, $paths, $migrations, $excluded, $initializers)` | `->registerMigrationHooks($file, $migrations, $initializers)` on the registered plugin |
| `create_migration_runner(...)`                                                                    | `DoctrinePlugin::get($slug)->migrationRunner($migrations, $initializers)`              |
| `EntityManagerFactory::getInstance()` (no slug)                                                   | `DoctrinePlugin::get($slug)->entityManager()`                                          |
| `EntityManagerFactory::getInstance($config)`                                                      | `DoctrinePlugin::fromFile($path)->withContext($context)->entityManager()`              |
| `EntityManagerFactory::reopenIfClosed()` (no slug)                                                | `DoctrinePlugin::get($slug)->reopenIfClosed()`                                         |
| `set_doctrine_plugin_slug($slug)` in the container                                                | `set_doctrine` with `@Tangible\Doctrine\DoctrinePlugin`                                |
| `new TransactionMiddleware($slug, …)`                                                             | `new TransactionMiddleware($plugin, …)`                                                |
| `dev_connection` in a config                                                                      | `connection` in a context: read whatever the dev mode                                  |
| A repository with no slug falling back to the first plugin                                        | Production: wire it. Tests: `DoctrinePlugin::useAsDefault()`                           |

`EntityManagerFactory::getInstanceForPlugin($slug)` stays as it is.
