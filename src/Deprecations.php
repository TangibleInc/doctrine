<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\Deprecations\Deprecation;

/**
 * Reports the package's deprecations through doctrine/deprecations, which is
 * silent unless the application turns it on. doctrine/deprecations counts and
 * deduplicates by link, so each deprecation has its own anchor.
 *
 * @internal
 */
final class Deprecations {
    private const LINK = 'https://github.com/TangibleInc/lms-monorepo/issues/551';

    public static function report(string $anchor, string $message, mixed ...$args): void {
        Deprecation::trigger('tangible/doctrine', self::LINK.'#'.$anchor, $message, ...$args);
    }
}
