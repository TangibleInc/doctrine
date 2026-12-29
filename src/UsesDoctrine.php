<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\ORM\EntityManager;

/**
 * Gives a repository its plugin's EntityManager, resolved on every call: the
 * instance behind a plugin is replaced when a failed command closes it or
 * when it is evicted, so a kept one would go stale.
 *
 * The container wires each repository to its plugin (set_doctrine()). Test
 * suites, which build repositories by hand, name a default instead
 * (DoctrinePlugin::useAsDefault()).
 */
trait UsesDoctrine {
    private ?DoctrinePlugin $doctrine = null;

    private ?string $doctrine_plugin_slug = null;

    /** The plugin whose EntityManager this repository uses. Wired by the container. */
    public function set_doctrine(DoctrinePlugin $doctrine): void {
        $this->doctrine = $doctrine;
    }

    /**
     * @deprecated 0.2 Wire the plugin with set_doctrine() (the container's
     *             `@Tangible\Doctrine\DoctrinePlugin` service).
     */
    public function set_doctrine_plugin_slug(string $plugin_slug): void {
        Deprecations::report('set_doctrine_plugin_slug', 'UsesDoctrine::set_doctrine_plugin_slug() is deprecated: wire the plugin with set_doctrine(DoctrinePlugin::get($slug)).');

        $this->doctrine_plugin_slug = $plugin_slug;
    }

    public function get_entity_manager(): EntityManager {
        if ($this->doctrine !== null) {
            return $this->doctrine->entityManager();
        }

        if ($this->doctrine_plugin_slug !== null) {
            return EntityManagerFactory::getInstanceForPlugin($this->doctrine_plugin_slug);
        }

        $default = EntityManagerFactory::getDefaultPlugin();
        if ($default !== null) {
            return $default->entityManager();
        }

        Deprecations::report('unwired-repository', '%s is not wired to a Doctrine plugin and falls back to the default EntityManager, which is deprecated: wire it with set_doctrine().', static::class);

        return EntityManagerFactory::legacyInstance();
    }

    /**
     * Replace this plugin's EntityManager if a failed flush or transaction
     * closed it, so the writes that come after in the same process still
     * work. See EntityManagerFactory::reopenIfClosed().
     */
    public function reopen_entity_manager(): EntityManager {
        if ($this->doctrine !== null) {
            return $this->doctrine->reopenIfClosed();
        }

        if ($this->doctrine_plugin_slug !== null) {
            return EntityManagerFactory::reopenIfClosed($this->doctrine_plugin_slug);
        }

        return EntityManagerFactory::getDefaultPlugin()?->reopenIfClosed() ?? EntityManagerFactory::reopenIfClosed();
    }
}
