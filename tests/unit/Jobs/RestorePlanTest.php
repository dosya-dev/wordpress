<?php
namespace Dosya\Backup\Tests\unit\Jobs;

use Dosya\Backup\Archive\Format;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Jobs\FixedSiteInfo;
use Dosya\Backup\Jobs\RestorePlan;
use PHPUnit\Framework\TestCase;

final class RestorePlanTest extends TestCase
{
    private function manifest(): Manifest
    {
        return Manifest::fromArray(['format' => 1, 'meta' => ['backup_id' => str_repeat('a', 32), 'created' => 1, 'kind' => 'full',
            'site' => ['home' => 'http://old.test', 'siteurl' => 'http://old.test', 'abspath' => '/var/www/old/', 'prefix' => 'wp_'], 'volumes' => []],
            'files' => [['p' => 'index.php', 't' => 1]], 'tables' => ['wp_posts' => ['schema' => ['b' => 'x', 'v' => 1, 'ho' => 64], 'parts' => []]],
            'views' => [], 'triggers' => [], 'warnings' => []]);
    }

    private function site(string $home, string $abs = '/var/www/old'): FixedSiteInfo
    {
        return new FixedSiteInfo(['home' => $home, 'abspath' => $abs, 'content_dir' => $abs . '/wp-content', 'prefix' => 'wpx_']);
    }

    public function testSameSiteRestoreIsNotAMigration(): void
    {
        $plan = RestorePlan::build($this->manifest(), $this->site('http://old.test/'), []);
        $this->assertFalse($plan['migration']);
        $this->assertSame([], $plan['pairs']);
        $this->assertSame('wpx_', $plan['new']['prefix']);
    }

    public function testProtectedPathsAreNeverRestored(): void
    {
        $same = RestorePlan::selector(RestorePlan::build($this->manifest(), $this->site('http://old.test'), []));
        $moved = RestorePlan::selector(RestorePlan::build($this->manifest(), $this->site('https://new.test', '/srv/new'), []));
        foreach ([$same, $moved] as $sel) {
            $this->assertFalse($sel('wp-config.php', Format::TYPE_FILE));
            $this->assertFalse($sel('wp-content/plugins/dosya-backup-restore-migration/dosya-backup.php', Format::TYPE_FILE));
            $this->assertFalse($sel('wp-content/mu-plugins/dosya-restore-guard.php', Format::TYPE_FILE));
            $this->assertTrue($sel('wp-content/plugins/akismet/akismet.php', Format::TYPE_FILE));
        }
        $this->assertTrue($same('.htaccess', Format::TYPE_FILE));
        foreach (['.htaccess', '.user.ini', 'php.ini', 'web.config'] as $f) {
            $this->assertFalse($moved($f, Format::TYPE_FILE), $f);
        }
        $this->assertTrue($moved('wp-content/uploads/.htaccess', Format::TYPE_FILE));
    }

    /** @dataProvider protectedAliases */
    public function testNoncanonicalOrCaseVariantOfProtectedPathIsRefused(string $path): void
    {
        $sel = RestorePlan::selector(['scope' => 'full', 'protected' => RestorePlan::ALWAYS_PROTECTED, 'paths' => null]);
        $this->assertFalse($sel($path, Format::TYPE_FILE));
    }

    public function protectedAliases(): array
    {
        return [
            ['./wp-config.php'], ['.\\wp-config.php'], ['.//wp-config.php'], ['foo/../wp-config.php'], ['/wp-config.php'],
            ['WP-CONFIG.PHP'], ['wp-config.php.'], ['wp-config.php::$DATA'],
            ['./wp-content/mu-plugins/dosya-restore-guard.php'], ['wp-content//mu-plugins/dosya-restore-guard.php'],
            ['wp-content/plugins/Dosya-Backup-Restore-Migration/dosya-backup.php'], ['wp-content/./dosya-restore.lock'],
        ];
    }

    public function testNoncanonicalPathIsRefusedEvenWhenSelected(): void
    {
        $sel = RestorePlan::selector(['scope' => 'files', 'protected' => RestorePlan::ALWAYS_PROTECTED, 'paths' => ['**']]);
        $this->assertTrue($sel('wp-content/uploads/a.jpg', Format::TYPE_FILE));
        $this->assertFalse($sel('./wp-content/uploads/a.jpg', Format::TYPE_FILE));
        $this->assertFalse($sel('wp-content/uploads/../../index.php', Format::TYPE_FILE));
    }

    public function testMigrationBuildsUrlAndPathPairs(): void
    {
        $plan = RestorePlan::build($this->manifest(), $this->site('https://new.test', '/srv/new'), []);
        $this->assertTrue($plan['migration']);
        $this->assertSame('https://new.test', $plan['pairs']['http://old.test']);
        $this->assertSame('/srv/new', $plan['pairs']['/var/www/old']);
    }

    /**
     * An archive naming another install's tables (b_posts next to ours on a
     * shared database) is refused when the restore is requested, before a job, snapshot or file exists.
     */
    public function testArchiveNamingAnotherInstallsTablesIsRefusedAtTheRequest(): void
    {
        $m = $this->manifest();
        $m->tables['b_posts'] = ['schema' => ['b' => 'x', 'v' => 1, 'ho' => 64], 'parts' => []];
        foreach (['full', 'db'] as $scope) {
            try {
                RestorePlan::build($m, $this->site('http://old.test'), ['scope' => $scope]);
                $this->fail($scope . ': no exception');
            } catch (DbException $e) {
                $this->assertStringContainsString('"b_posts"', $e->getMessage());
                $this->assertStringContainsString('table prefix "wpx_"', $e->getMessage());
            }
        }
        // a files-only restore never touches the database, so the archive's table list is not its concern
        $this->assertSame('files', RestorePlan::build($m, $this->site('http://old.test'), ['scope' => 'files'])['scope']);
    }

    public function testMultisiteTablesOfTheSameBasePrefixAreAccepted(): void
    {
        $m = $this->manifest();
        $m->tables['wp_2_posts'] = ['schema' => ['b' => 'x', 'v' => 1, 'ho' => 64], 'parts' => []];
        $m->tables['wp_sitemeta'] = ['schema' => ['b' => 'x', 'v' => 1, 'ho' => 64], 'parts' => []];
        $plan = RestorePlan::build($m, $this->site('http://old.test'), []);
        $this->assertSame('wpx_', $plan['new']['prefix']);
        $this->assertSame('wp_', $plan['old']['prefix']);
    }

    public function testScopeAndPathSelection(): void
    {
        $plan = RestorePlan::build($this->manifest(), $this->site('http://old.test'), ['scope' => 'files', 'paths' => ['wp-content/uploads/**']]);
        $sel = RestorePlan::selector($plan);
        $this->assertTrue($sel('wp-content/uploads/a.jpg', Format::TYPE_FILE));
        $this->assertFalse($sel('index.php', Format::TYPE_FILE));
        $this->assertTrue($sel('wp-content', Format::TYPE_DIR));
        $this->assertFalse($plan['snapshot']);
        $db = RestorePlan::selector(RestorePlan::build($this->manifest(), $this->site('http://old.test'), ['scope' => 'db']));
        $this->assertFalse($db('index.php', Format::TYPE_FILE));
    }

    public function testAPathThatDiffersInCaseIsAnotherSite(): void
    {
        $m = $this->manifest();
        $m->meta['site']['home'] = $m->meta['site']['siteurl'] = 'http://Old.test/Blog';
        $this->assertFalse(RestorePlan::build($m, $this->site('HTTP://old.test/Blog'), [])['migration'], 'the host does not know case');
        $moved = RestorePlan::build($m, $this->site('http://old.test/blog'), []);
        $this->assertTrue($moved['migration']);
        $this->assertSame('http://old.test/blog', $moved['pairs']['http://Old.test/Blog']);
    }
}
