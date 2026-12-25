<?php
namespace Dosya\Backup\Jobs;

use Dosya\Backup\Archive\Format;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Db\TableNames;
use Dosya\Backup\Db\UrlPairs;
use Dosya\Backup\Scan\Excludes;
use Dosya\Backup\Support\PathGuard;

final class RestorePlan
{
    public const ALWAYS_PROTECTED = [
        'wp-config.php', 'wp-content/plugins/dosya-backup-restore-migration/**', 'wp-content/mu-plugins/dosya-restore-guard.php',
        'wp-content/dosya-restore.lock', 'wp-content/dosya-backup-local/**', 'wp-content/dosya-restore-staging/**',
    ];
    public const MIGRATION_PROTECTED = ['.htaccess', '.user.ini', 'php.ini', 'web.config'];

    public static function build(Manifest $m, SiteInfo $target, array $opts): array
    {
        $scope = $opts['scope'] ?? 'full';
        if (!in_array($scope, ['full', 'db', 'files'], true)) {
            throw new \InvalidArgumentException('scope must be full, db or files');
        }
        if ($scope === 'db' && !$m->tables) {
            throw new \InvalidArgumentException('This backup has no database.');
        }
        if ($scope === 'files' && !$m->files) {
            throw new \InvalidArgumentException('This backup has no files.');
        }
        $site = $m->meta['site'];
        if ($scope !== 'files') {
            // refused at the request, before the job, the safety snapshot or any file is touched
            TableNames::assertRestorable($m, (string) $site['prefix'], $target->tablePrefix());
        }
        $oldHome = rtrim((string) $site['home'], '/');
        $newHome = rtrim((string) ($opts['new_url'] ?? $target->homeUrl()), '/');
        $oldAbs = rtrim((string) $site['abspath'], '/');
        $newAbs = rtrim($target->absPath(), '/');
        $migration = !self::sameAddress($oldHome, $newHome) || $oldAbs !== $newAbs;
        $pairs = [];
        if ($migration) {
            $pairs = UrlPairs::build($oldHome, $newHome, $oldAbs, $newAbs);
            $oldSite = rtrim((string) ($site['siteurl'] ?? $oldHome), '/');
            $newSite = rtrim($target->siteUrl() ?: $newHome, '/');
            if ($oldSite !== $oldHome) {
                $pairs = UrlPairs::build($oldSite, $newSite) + $pairs;
            }
        }
        return [
            'backup_id' => (string) $m->meta['backup_id'],
            'scope' => $scope,
            'tables' => isset($opts['tables']) ? array_values($opts['tables']) : null,
            'paths' => isset($opts['paths']) ? array_values($opts['paths']) : null,
            'migration' => $migration,
            'old' => ['home' => $oldHome, 'abspath' => $oldAbs, 'prefix' => (string) $site['prefix']],
            'new' => ['home' => $newHome, 'abspath' => $newAbs, 'prefix' => $target->tablePrefix()],
            'pairs' => $pairs,
            'protected' => $migration ? array_merge(self::ALWAYS_PROTECTED, self::MIGRATION_PROTECTED) : self::ALWAYS_PROTECTED,
            'snapshot' => ($opts['snapshot'] ?? true) && $scope !== 'files',
            'health' => (bool) ($opts['health'] ?? true),
        ];
    }

    /** The scheme and the host do not know upper and lower case, the path does: /Blog and /blog are two sites. */
    private static function sameAddress(string $a, string $b): bool
    {
        $lower = function (string $url): string {
            return (string) preg_replace_callback('#^[^/]*//[^/]*#', function (array $m): string { return strtolower($m[0]); }, $url);
        };
        return $lower($a) === $lower($b);
    }

    /**
     * Decides which archive entries a restore writes. Paths that are not in canonical form are refused here and by
     * the restorer's destination resolution (both use PathGuard), and protected paths compare on a case- and
     * Windows-alias-folded key, so "./wp-config.php" or "WP-CONFIG.PHP" cannot slip past the protected list.
     */
    public static function selector(array $plan): callable
    {
        $protects = self::protects($plan);
        $only = $plan['paths'] ? new Excludes($plan['paths']) : null;
        return function (string $path, int $type) use ($plan, $protects, $only): bool {
            if ($plan['scope'] === 'db' || !PathGuard::isCanonical($path) || $protects($path)) {
                return false;
            }
            return $only === null || $only->matches($path) || $type === Format::TYPE_DIR;
        };
    }

    /**
     * The protected-path match on its own: true when a site-relative path is one a restore must never write. The
     * selector judges the archive's spelling of a path; the restorer runs this again on the path the destination
     * really resolves to, so an existing in-site symlink (wp-content/uploads/alias -> ../..) cannot carry an entry
     * onto wp-config.php or into the plugin's own folder.
     */
    public static function protects(array $plan): callable
    {
        $protected = new Excludes(array_map('strtolower', $plan['protected']));
        return function (string $rel) use ($protected): bool {
            return $protected->matches(PathGuard::foldKey($rel));
        };
    }
}
