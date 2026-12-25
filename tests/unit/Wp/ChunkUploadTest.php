<?php
namespace Dosya\Backup\Tests\unit\Wp;

use Dosya\Backup\Archive\BackupReader;
use Dosya\Backup\Archive\FileSource;
use Dosya\Backup\Archive\Format;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Archive\Source;
use Dosya\Backup\Jobs\LocalStore;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\unit\Support\ArchiveFixture;
use Dosya\Backup\Wp\Admin\ChunkUpload;
use Dosya\Backup\Wp\Admin\MissingBaseException;
use PHPUnit\Framework\TestCase;

final class ChunkUploadTest extends TestCase
{
    private string $tmp;
    private LocalStore $store;
    private string $src;
    private string $backupId;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cu-' . bin2hex(random_bytes(4));
        $this->store = new LocalStore($this->tmp . '/store');
        $this->src = $this->tmp . '/src';
        [$m] = ArchiveFixture::build($this->src, ['a.txt' => ['t' => Format::TYPE_FILE, 'data' => random_bytes(5000)]]);
        foreach ($m->meta['volumes'] as $i => $v) {
            $m->meta['volumes'][$i]['sha256'] = hash_file('sha256', sprintf('%s/v%04d.dosya', $this->src, $v['v']));
        }
        $m->meta += ['scope' => 'full', 'label' => '', 'site' => ['home' => 'http://x', 'abspath' => '/x/', 'prefix' => 'wp_']];
        $m->saveGz($this->src . '/manifest.json.gz');
        $this->backupId = $m->meta['backup_id'];
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->tmp);
    }

    private function send(ChunkUpload $up, string $uploadId, string $name, int $chunk = 700): void
    {
        $bytes = file_get_contents($this->src . '/' . $name);
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $part = $this->tmp . '/part';
            file_put_contents($part, substr($bytes, $offset, $chunk));
            $offset = $up->receive($uploadId, $name, $offset, strlen($bytes), $part)['next'];
        }
    }

    public function testUploadsResumeAndImportIntoTheStore(): void
    {
        $up = new ChunkUpload($this->store);
        $uid = bin2hex(random_bytes(16));
        $this->send($up, $uid, 'manifest.json.gz');
        $part = $this->tmp . '/p0';
        file_put_contents($part, 'xx');
        $this->assertSame(['next' => 0], $up->receive($uid, 'v0001.dosya', 50, 9999, $part));
        $this->send($up, $uid, 'v0001.dosya');
        $this->assertSame($this->backupId, $up->finish($uid));
        $this->assertSame([$this->backupId], array_column($this->store->list(), 'id'));
        $this->assertDirectoryDoesNotExist($this->store->incomingDir($uid));
    }

    public function testRejectsDamagedVolumesAndOddNames(): void
    {
        $up = new ChunkUpload($this->store);
        $uid = bin2hex(random_bytes(16));
        $this->send($up, $uid, 'manifest.json.gz');
        $vol = $this->src . '/v0001.dosya';
        $b = file_get_contents($vol);
        $b[100] = chr(ord($b[100]) ^ 1);
        file_put_contents($vol, $b);
        $this->send($up, $uid, 'v0001.dosya');
        try {
            $up->finish($uid);
            $this->fail('expected damaged volume to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('damaged', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $up->receive($uid, '../../evil.php', 0, 1, $this->tmp . '/part');
    }

    public function testFailedFinishRemovesTheIncomingDirectory(): void
    {
        $up = new ChunkUpload($this->store);
        $uid = bin2hex(random_bytes(16));
        $this->send($up, $uid, 'manifest.json.gz');
        try {
            $up->finish($uid);
            $this->fail('expected a missing volume to be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('missing', $e->getMessage());
        }
        $this->assertFalse(is_dir($this->store->incomingDir($uid)));
    }

    /**
     * A full backup and the nights after it, each with one new file and reading every volume before it.
     * @return array<string,string> backup id => its folder, oldest first
     */
    private function chain(int $nights, bool $withSizes = true): array
    {
        $out = [];
        $rows = [];
        $sizes = [];
        for ($n = 1; $n <= $nights; $n++) {
            $dir = $this->tmp . '/night' . $n;
            [$m] = ArchiveFixture::build($dir, ["f$n.txt" => ['t' => Format::TYPE_FILE, 'data' => random_bytes(3000 + $n)]]);
            $id = $m->meta['backup_id'];
            $m->files = array_merge($rows, $m->files);
            $rows = $m->files;
            foreach ($m->meta['volumes'] as $i => $v) {
                $m->meta['volumes'][$i]['sha256'] = hash_file('sha256', sprintf('%s/v%04d.dosya', $dir, $v['v']));
            }
            $m->meta = ['kind' => $n === 1 ? 'full' : 'incremental', 'created' => 1700000000 + $n * 86400] + $m->meta
                + ['scope' => 'full', 'label' => '', 'site' => ['home' => 'http://x', 'abspath' => '/x/', 'prefix' => 'wp_']];
            if ($withSizes) {
                $m->meta['ref_volumes'] = $sizes;
            }
            $m->saveGz($dir . '/manifest.json.gz');
            foreach ($m->meta['volumes'] as $v) {
                $sizes[] = ['b' => $id, 'v' => (int) $v['v'], 'size' => (int) $v['size']];
            }
            $out[$id] = $dir;
        }
        return $out;
    }

    private function import(string $dir, ?string $uid = null): string
    {
        $this->src = $dir;
        $up = new ChunkUpload($this->store);
        $uid = $uid ?? bin2hex(random_bytes(16));
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (filesize($f) > 0) {
                $this->send($up, $uid, basename($f), 1 << 20);
            }
        }
        return $up->finish($uid);
    }

    /** @return array<string,string> every file of a stored backup */
    private function contents(string $id): array
    {
        $r = new BackupReader(function (string $b, int $v): Source { return new FileSource($this->store->volumePath($b, $v)); });
        $out = [];
        foreach ($this->store->load($id)->files as $f) {
            $out[(string) $f['p']] = $r->readAll($f['loc']);
        }
        return $out;
    }

    /** @dataProvider sizesKnown */
    public function testAChainUploadedOldestFirstIsReadableAgain(bool $withSizes): void
    {
        $chain = $this->chain(5, $withSizes);
        foreach ($chain as $id => $dir) {
            $this->assertSame($id, $this->import($dir));
        }
        $this->assertCount(5, $this->store->list());
        $this->assertSame(['f1.txt', 'f2.txt', 'f3.txt', 'f4.txt', 'f5.txt'], array_keys($this->contents((string) array_key_last($chain))));
    }

    /** The first manifests of incremental backups did not name the sizes. */
    public static function sizesKnown(): array
    {
        return ['with the sizes' => [true], 'without' => [false]];
    }

    public function testAMissingEarlierBackupIsNamedAndTheUploadIsKept(): void
    {
        [$first, $second] = array_keys($chain = $this->chain(2));
        $uid = bin2hex(random_bytes(16));
        try {
            $this->import($chain[$second], $uid);
            $this->fail('expected the missing earlier backup to be named');
        } catch (MissingBaseException $e) {
            $this->assertSame("This backup builds on the earlier backup $first. Upload that one first.", $e->getMessage());
        }
        $this->assertSame([], $this->store->list());
        $this->import($chain[$first]);
        // the volumes are still there: choosing the same files again sends nothing twice
        $size = filesize($chain[$second] . '/v0001.dosya');
        file_put_contents($this->tmp . '/part', 'x');
        $this->assertSame(['next' => $size], (new ChunkUpload($this->store))->receive($uid, 'v0001.dosya', 0, $size, $this->tmp . '/part'));
        $this->assertSame($second, $this->import($chain[$second], $uid));
        $this->assertDirectoryDoesNotExist($this->store->incomingDir($uid));
    }

    public function testAnEarlierBackupThatIsStillBeingMadeCountsAsMissing(): void
    {
        [$first, $second] = array_keys($chain = $this->chain(2));
        Fs::ensureDir($this->store->backupDir($first) . '/volumes');
        copy($chain[$first] . '/v0001.dosya', $this->store->volumePath($first, 1));
        $this->expectException(MissingBaseException::class);
        $this->expectExceptionMessage($first);
        $this->import($chain[$second]);
    }

    public function testADamagedEarlierBackupIsNamedAndUploadingItAgainRepairsIt(): void
    {
        [$first, $second] = array_keys($chain = $this->chain(2));
        $this->import($chain[$first]);
        $vol = $this->store->volumePath($first, 1);
        file_put_contents($vol, substr((string) file_get_contents($vol), 0, 500));
        try {
            $this->import($chain[$second]);
            $this->fail('expected the damaged earlier backup to be named');
        } catch (MissingBaseException $e) {
            $this->assertSame("This backup builds on the earlier backup $first, which is damaged on this site. Upload that one again first.", $e->getMessage());
        }
        $this->assertSame($first, $this->import($chain[$first]));
        $this->assertSame($second, $this->import($chain[$second]));
        $this->assertCount(2, $this->contents($second));
    }

    public function testAnUploadNeverReplacesAnotherBackupWithTheSameId(): void
    {
        [$first] = array_keys($chain = $this->chain(1));
        $this->import($chain[$first]);
        $before = hash_file('sha256', $this->store->volumePath($first, 1));
        [$m] = ArchiveFixture::build($this->tmp . '/other', ['f1.txt' => ['t' => Format::TYPE_FILE, 'data' => random_bytes(900)]]);
        $m->meta['backup_id'] = $first;
        $m->files[0]['loc']['b'] = $first;
        $m->meta['volumes'][0]['sha256'] = hash_file('sha256', $this->tmp . '/other/v0001.dosya');
        $m->meta += ['site' => ['home' => 'http://y']];
        $m->saveGz($this->tmp . '/other/manifest.json.gz');
        try {
            $this->import($this->tmp . '/other');
            $this->fail('expected the other backup to be refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('This site already has another backup with the same id.', $e->getMessage());
        }
        $this->assertSame($before, hash_file('sha256', $this->store->volumePath($first, 1)));
    }

    /** @dataProvider hostileRefs */
    public function testAHostileManifestCannotNameFilesOutsideTheStore(string $b, $v): void
    {
        file_put_contents($this->tmp . '/v0001.dosya', 'outside');
        $m = Manifest::loadGz($this->src . '/manifest.json.gz');
        $row = $m->files[0];
        $row['loc']['b'] = $b;
        $row['loc']['v'] = $v;
        $m->files[] = $row;
        $m->meta['ref_volumes'] = [['b' => $b, 'v' => $v, 'size' => 7]];
        $m->saveGz($this->src . '/manifest.json.gz');
        try {
            $this->import($this->src);
            $this->fail('expected the manifest to be refused');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e, $e->getMessage());
        }
        $this->assertSame([], $this->store->list());
    }

    public static function hostileRefs(): array
    {
        return ['a path' => ['../..', 1], 'a path with the right length' => [str_pad('../../', 32, 'a'), 1], 'a line end' => [str_repeat('a', 32) . "\n", 1],
            'a volume number that is a path' => [str_repeat('a', 32), '../../../v0001.dosya']];
    }

    public function testALinkedVolumeOfAnEarlierBackupIsNotAccepted(): void
    {
        [$first, $second] = array_keys($chain = $this->chain(2));
        $this->import($chain[$first]);
        $vol = $this->store->volumePath($first, 1);
        rename($vol, $this->tmp . '/elsewhere');
        symlink($this->tmp . '/elsewhere', $vol);
        $this->expectException(MissingBaseException::class);
        $this->import($chain[$second]);
    }
}
