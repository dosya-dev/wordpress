<?php
namespace Dosya\Backup\Tests\unit\Jobs;

use Dosya\Backup\Jobs\LocalStore;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Archive\Manifest;
use PHPUnit\Framework\TestCase;

final class LocalStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ls-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->dir);
    }

    public function testPrefersAFolderOutsideTheWebRoot(): void
    {
        $yes = function (): bool { return true; };
        $no = function (): bool { return false; };
        $this->assertSame('/var/www/dosya-backups/abc', LocalStore::chooseDir('/var/www/html/', '/var/www/html/wp-content', '/var/www/html', 'abc', $yes));
        $this->assertSame('/var/www/html/wp-content/dosya-backup-local/abc', LocalStore::chooseDir('/var/www/html/', '/var/www/html/wp-content', '/var/www/html', 'abc', $no));
        $this->assertSame('/home/u/public_html/wp/wp-content/dosya-backup-local/abc', LocalStore::chooseDir('/home/u/public_html/wp/', '/home/u/public_html/wp/wp-content', '/home/u/public_html', 'abc', $yes));
        $this->assertSame('/x/wp-content/dosya-backup-local/abc', LocalStore::chooseDir('/x/', '/x/wp-content', '', 'abc', $yes));
    }

    public function testEnsureWritesDenyFiles(): void
    {
        $s = new LocalStore($this->dir);
        $s->ensure();
        foreach (['index.php', '.htaccess', 'web.config'] as $f) {
            $this->assertFileExists($this->dir . '/' . $f);
        }
    }

    public function testListAndPruneKeepNewestAndDropStaleIncomplete(): void
    {
        $s = new LocalStore($this->dir);
        $s->ensure();
        $ids = [];
        foreach ([[100, ''], [200, ''], [300, 'pre-restore'], [400, ''], [500, 'pre-restore'], [600, 'pre-restore']] as [$created, $label]) {
            $id = bin2hex(random_bytes(16));
            mkdir($s->backupDir($id) . '/volumes', 0777, true);
            file_put_contents($s->publicManifestPath($id), json_encode(['format' => 1, 'backup_id' => $id, 'created' => $created,
                'kind' => 'full', 'scope' => 'full', 'label' => $label, 'volumes' => [['v' => 1, 'size' => 10, 'sha256' => 'x']], 'refs' => []]));
            $ids[$created] = $id;
        }
        $stale = bin2hex(random_bytes(16));
        mkdir($s->backupDir($stale), 0777, true);
        touch($s->backupDir($stale), 1000);

        $this->assertSame([600, 500, 400, 300, 200, 100], array_column($s->list(), 'created'));
        $deleted = $s->prune(2, 2, 1000 + 2 * 86400);
        sort($deleted);
        $expected = [$ids[100], $ids[300], $stale];
        sort($expected);
        $this->assertSame($expected, $deleted);
        $this->assertSame([600, 500, 400, 200], array_column($s->list(), 'created'));
    }

    /** @param list<array{b:string,v:int}> $refs */
    private function stored(LocalStore $s, int $created, bool $uploaded = false, array $refs = []): string
    {
        $id = bin2hex(random_bytes(16));
        mkdir($s->backupDir($id) . '/volumes', 0777, true);
        file_put_contents($s->publicManifestPath($id), json_encode(['format' => 1, 'backup_id' => $id, 'created' => $created,
            'kind' => $refs === [] ? 'full' : 'incremental', 'scope' => 'full', 'label' => '', 'volumes' => [['v' => 1, 'size' => 10, 'sha256' => 'x']], 'refs' => $refs]));
        $s->writeLocalMeta($id, '', 'http://x', $uploaded);
        return $id;
    }

    public function testAnUploadedBackupStaysAWeekAndTakesNoPlaceOfTheOwnOnes(): void
    {
        $now = time();
        $s = new LocalStore($this->dir);
        $own = [$this->stored($s, $now - 100), $this->stored($s, $now - 200)];
        $base = $this->stored($s, $now - 40 * 86400, true);
        $later = $this->stored($s, $now - 39 * 86400, true, [['b' => $base, 'v' => 1]]);
        $newer = $this->stored($s, $now - 10, true);
        $this->assertSame([], $s->prune(2, 2, $now));

        // the earlier one was uploaded eight days ago, the one that reads it only yesterday
        touch($s->localMetaPath($base), $now - 8 * 86400);
        touch($s->localMetaPath($later), $now - 86400);
        $this->assertSame([], $s->prune(2, 2, $now));

        foreach ([$base, $later, $newer] as $id) {
            touch($s->localMetaPath($id), $now - 8 * 86400);
        }
        $deleted = $s->prune(2, 2, $now);
        sort($deleted);
        $expected = [$own[1], $base, $later];
        sort($expected);
        $this->assertSame($expected, $deleted, 'after a week they are judged by their age like every other backup');
    }

    public function testGivenUpUploadsGoAfterEightDays(): void
    {
        $now = time();
        $s = new LocalStore($this->dir);
        $s->ensure();
        $dirs = [];
        foreach (['old' => 9, 'recent' => 7] as $k => $days) {
            $dirs[$k] = $s->incomingDir(bin2hex(random_bytes(16)));
            mkdir($dirs[$k], 0777, true);
            foreach (['manifest.json.gz', 'v0001.dosya'] as $f) {
                file_put_contents($dirs[$k] . '/' . $f, 'x');
                touch($dirs[$k] . '/' . $f, $now - $days * 86400);
            }
            touch($dirs[$k], $now - $days * 86400);
        }
        // the last piece of a big volume changes the file, not the folder
        $dirs['going on'] = $s->incomingDir(bin2hex(random_bytes(16)));
        mkdir($dirs['going on']);
        file_put_contents($dirs['going on'] . '/v0001.dosya', 'x');
        touch($dirs['going on'], $now - 20 * 86400);
        mkdir($this->dir . '/incoming/notes');
        touch($this->dir . '/incoming/notes', $now - 20 * 86400);
        $s->prune(2, 2, $now);
        $this->assertDirectoryDoesNotExist($dirs['old']);
        $this->assertDirectoryExists($dirs['recent']);
        $this->assertDirectoryExists($dirs['going on']);
        $this->assertDirectoryExists($this->dir . '/incoming/notes');
    }

    public function testListSkipsMalformedPublicManifests(): void
    {
        $s = new LocalStore($this->dir);
        $s->ensure();
        $bad = bin2hex(random_bytes(16));
        mkdir($s->backupDir($bad), 0777, true);
        file_put_contents($s->publicManifestPath($bad), json_encode(['format' => 1, 'backup_id' => $bad, 'created' => 1]));
        $good = bin2hex(random_bytes(16));
        mkdir($s->backupDir($good), 0777, true);
        file_put_contents($s->publicManifestPath($good), json_encode(['format' => 1, 'backup_id' => $good, 'created' => 5,
            'kind' => 'full', 'volumes' => [['v' => 1], ['v' => 2, 'size' => 7]], 'refs' => []]));
        $list = $s->list();
        $this->assertSame([$good], array_column($list, 'id'));
        $this->assertSame(7, $list[0]['size']);
    }

    public function testEnsureWritesDenyFilesIntoTheDosyaBackupsParent(): void
    {
        $s = new LocalStore($this->dir . '/dosya-backups/site');
        $s->ensure();
        $this->assertFileExists($this->dir . '/dosya-backups/index.php');
        $this->assertFileExists($this->dir . '/dosya-backups/.htaccess');
    }

    public function testRejectsNonHexIds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new LocalStore($this->dir))->backupDir('../../etc');
    }

    private function complete(LocalStore $s, array $meta = [], array $tables = []): string
    {
        $id = bin2hex(random_bytes(16));
        mkdir($s->backupDir($id) . '/volumes', 0777, true);
        Manifest::fromArray(['format' => 1, 'meta' => $meta + ['backup_id' => $id, 'created' => 5, 'kind' => 'full', 'volumes' => [['v' => 1, 'size' => 10, 'sha256' => 'x']]],
            'files' => [], 'tables' => $tables, 'views' => [], 'triggers' => [], 'warnings' => []])->saveGz($s->manifestPath($id));
        return $id;
    }

    public function testABackupWhosePublicManifestIsCutOffIsStillThere(): void
    {
        $s = new LocalStore($this->dir);
        $s->ensure();
        $cut = $this->complete($s, ['scope' => 'full']);
        file_put_contents($s->publicManifestPath($cut), '{"format":1,"backup_id":"');
        $none = $this->complete($s, ['scope' => 'full']);
        foreach ([$cut, $none] as $id) {
            touch($s->backupDir($id), 1000);
            foreach (['', '/volumes', '/manifest.json.gz', '/manifest.public.json'] as $p) {
                if (file_exists($s->backupDir($id) . $p)) {
                    touch($s->backupDir($id) . $p, 1000);
                }
            }
        }
        $this->assertSame([], $s->prune(5, 5, 1000 + 9 * 86400));
        $ids = array_column($s->list(), 'id');
        sort($ids);
        $want = [$cut, $none];
        sort($want);
        $this->assertSame($want, $ids);
        $this->assertSame($cut, json_decode((string) file_get_contents($s->publicManifestPath($cut)), true)['backup_id']);
        $this->assertSame([], glob($s->backupDir($cut) . '/*.tmp'));
    }

    public function testAnEarlyBackupThatDoesNotNameItsScopeShowsWhatItHolds(): void
    {
        $s = new LocalStore($this->dir);
        $s->ensure();
        $id = $this->complete($s, [], ['wp_posts' => ['schema' => null, 'parts' => []]]);
        file_put_contents($s->publicManifestPath($id), json_encode(['format' => 1, 'backup_id' => $id, 'created' => 5, 'kind' => 'full', 'volumes' => [], 'refs' => []]));
        $this->assertSame('db', $s->list()[0]['scope']);
    }

    public function testDocRootFromTheAddress(): void
    {
        $this->assertSame('/home/u/public_html', LocalStore::docRoot('/home/u/public_html/', 'https://a.com'));
        $this->assertSame('/home/u/public_html', LocalStore::docRoot('/home/u/public_html/wp/', 'https://a.com/wp'));
        $this->assertSame('', LocalStore::docRoot('/srv/core/', 'https://a.com/wp'));
    }

    public function testOtherAccountsCannotReadTheBackups(): void
    {
        $mode = function (string $d): int { clearstatcache(); return fileperms($d) & 0777; };
        mkdir($this->dir);
        $dir = $this->dir . '/dosya-backup-local/abc';
        (new LocalStore($dir, $this->dir))->ensure();
        $this->assertSame(0700, $mode($dir));
        chmod($dir, 0755);
        (new LocalStore($dir, $this->dir))->ensure();
        $this->assertSame(0700, $mode($dir), 'a folder an earlier version made is closed too');
        $own = $this->dir . '/my-backups';
        (new LocalStore($own, $this->dir))->ensure();
        $this->assertNotSame(0, $mode($own) & 0055, 'a folder the site chose itself stays as it is');
    }
}
