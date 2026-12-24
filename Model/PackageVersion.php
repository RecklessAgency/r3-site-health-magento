<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

use Composer\InstalledVersions;
use Throwable;

/**
 * The module's version, whether Composer installed it or it sits in app/code.
 */
class PackageVersion
{
    public const NAME = 'reckless/module-site-health';

    public function get(): ?string
    {
        try {
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::NAME)) {
                $version = InstalledVersions::getPrettyVersion(self::NAME);
                if ($version !== null) {
                    return $version;
                }
            }

            // app/code: Composer does not know the module, so read its own composer.json.
            $json = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);
            $version = is_array($json) ? ($json['version'] ?? null) : null;

            return is_string($version) && preg_match('/^[0-9A-Za-z.+-]{1,40}$/D', $version) ? $version : null;
        } catch (Throwable) {
            return null;
        }
    }
}
