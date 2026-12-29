<?php

declare(strict_types=1);

// A plugin's Doctrine identity, as a plugin's doctrine.php states it.
return [
    'plugin_slug' => 'tngtest',
    'entity_paths' => [__DIR__.'/Entity'],
    'proxy_dir' => sys_get_temp_dir().'/tangible-doctrine-test-proxies',
    'excluded_tables' => ['ddd_outbox'],
];
