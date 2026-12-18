<?php

namespace App\Support;

/**
 * Brief K2: asset cache-busting by file CONTENT (sha256, 16 chars), never mtime.
 * Zip deploys preserve/normalise mtimes while .htaccess serves assets immutable
 * for a year, so an mtime stamp can leave browsers/CDN on stale JS against new
 * HTML (the Brief K dead-checkout root cause). A content hash changes exactly
 * when the file changes. Mirrors GuestCheckoutPageController::assetVersion().
 */
final class AssetVersion
{
    /** Version for one public-relative asset path, e.g. 'panel-assets/session.js'. */
    public static function for(string $publicRelativePath): string
    {
        return self::forPaths([public_path($publicRelativePath)]);
    }

    /** Combined version for a set of absolute file paths. */
    public static function forPaths(array $absolutePaths): string
    {
        $hash = hash_init('sha256');
        foreach ($absolutePaths as $p) {
            hash_update($hash, $p.':'.(is_file($p) ? (string) hash_file('sha256', $p) : 'missing').';');
        }

        return substr(hash_final($hash), 0, 16);
    }
}
