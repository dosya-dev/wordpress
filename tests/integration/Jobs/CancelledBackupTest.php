<?php
namespace Dosya\Backup\Tests\integration\Jobs;

use Dosya\Backup\Jobs\Abortable;
use Dosya\Backup\Jobs\BackupJob;
use Dosya\Backup\Jobs\FixedSiteInfo;
use Dosya\Backup\Jobs\JobStore;
use Dosya\Backup\Jobs\LocalStore;
use Dosya\Backup\Jobs\PrevIndex;
use Dosya\Backup\Jobs\Steppable;
use Dosya\Backup\Jobs\StepRunner;
use Dosya\Backup\Restore\Staging;
use Dosya\Backup\Scan\Excludes;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\integration\DbTestCase;

/** Half a backup is a copy of the site's files and database that no list shows: it goes with the job that made it. */
final class CancelledBackupTest extends DbTestCase
{
    private const WORKING = ['entries.jsonl', 'files.jsonl', PrevIndex::INDEX, PrevIndex::ROWS];

    private string $root;
    private LocalStore $store;
    private JobStore $jobs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cb-' . bin2hex(random_bytes(4));
        foreach (['index.php' => '<?php', 'wp-content/uploads/a.txt' => 'A', 'wp-content/uploads/b.bin' => random_bytes(300000)] as $p => $data) {
            Fs::ensureDir(dirname($this->root . '/' . $p));
            file_put_contents($this->root . '/' . $p, $data);
        }
        // the folder a host without a writable place outside the web root gets
        $this->store = new LocalStore($this->root . '/wp-content/dosya-backup-local/k3y');
        $t = $this->db->ident($this->prefix . 'posts');
        $this->db->exec("CREATE TABLE $t (ID BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, post_title TEXT)");
        for ($i = 0; $i < 20; $i++) { $this->db->exec("INSERT INTO $t (post_title) VALUES ('post $i')"); }
        $this->jobs = new JobStore($this->db);
        $this->jobs->install();
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->root);
        parent::tearDown();
    }

    private function job(): BackupJob
    {
        $site = new FixedSiteInfo(['home' => 'http://a.test', 'abspath' => $this->root, 'content_dir' => $this->root . '/wp-content', 'prefix' => $this->prefix]);
        return new BackupJob($this->db, $this->store, $site, new Excludes(Excludes::defaults()), 3, 1024 * 1024, 64 * 1024);
    }

    private function runner(?callable $factory = null): StepRunner
    {
        return new StepRunner($this->db, $this->jobs, $factory ?? function (): Steppable { return $this->job(); });
    }

    /** A step ends after two things done, so there are many of them. */
    private function budget(): Budget
    {
        $tick = 0.0;
        return new Budget(1.5, 0, function () use (&$tick): float { $tick += 1.0; return $tick; });
    }

    private function begin(): string
    {
        return $this->jobs->create('backup', BackupJob::initialCursor('full'));
    }

    private function steps(): int
    {
        $id = $this->begin();
        for ($n = 0; !StepRunner::isTerminal($this->jobs->get($id)['state']); $n++) {
            $this->runner()->step($id, $this->budget());
        }
        $this->assertSame('done', $this->jobs->get($id)['state'], (string) $this->jobs->get($id)['error']);
        $this->assertGreaterThan(10, $n);
        foreach ($this->store->list() as $b) {
            $this->store->delete($b['id']);
        }
        return $n;
    }

    /** What the job may leave: nothing, or a backup that is complete and has no working files. */
    private function assertCleanStore(string $when): bool
    {
        $left = array_values(array_diff(scandir($this->store->dir()) ?: [], ['.', '..', '.htaccess', 'index.php', 'web.config']));
        $whole = array_column($this->store->list(), 'id');
        $this->assertSame($whole, $left, $when);
        foreach ($whole as $id) {
            foreach ($this->store->load($id)->meta['volumes'] as $v) {
                $this->assertSame($v['sha256'], hash_file('sha256', $this->store->volumePath($id, (int) $v['v'])), $when);
            }
            foreach (self::WORKING as $f) {
                $this->assertFileDoesNotExist($this->store->backupDir($id) . '/' . $f, $when);
            }
            $this->store->delete($id);
        }
        return $whole !== [];
    }

    public function testACancelAfterAnyStepLeavesNoHalfBackup(): void
    {
        $whole = [];
        $steps = $this->steps();
        for ($n = 1; $n < $steps; $n++) {
            $id = $this->begin();
            for ($i = 0; $i < $n; $i++) {
                $this->runner()->step($id, $this->budget());
            }
            $this->assertTrue($this->runner()->cancel($id));
            $whole[] = $this->assertCleanStore('after step ' . $n);
        }
        sort($whole);
        $this->assertSame([false, true], array_values(array_unique($whole)), 'one that was finished but for the tidying up stays');
    }

    public function testACancelDuringAnyStepLeavesNoHalfBackup(): void
    {
        $steps = $this->steps();
        for ($n = 0; $n < $steps; $n++) {
            $id = $this->begin();
            for ($i = 0; $i < $n; $i++) {
                $this->runner()->step($id, $this->budget());
            }
            $runner = $this->runner(function () use ($id): Steppable {
                $this->jobs->cancel($id); // read by the runner before, saved by it after
                return $this->job();
            });
            $this->assertSame('cancelled', $runner->step($id, $this->budget())['state']);
            $this->assertCleanStore('during step ' . ($n + 1));
        }
    }

    public function testABackupThatFailsLeavesNoHalfBackup(): void
    {
        $id = $this->begin();
        while ($this->jobs->get($id)['state'] !== 'archive') {
            $this->runner()->step($id, $this->budget());
        }
        $this->assertDirectoryExists($this->store->backupDir($this->jobs->get($id)['cursor']['id']));
        $runner = $this->runner(function (): Steppable {
            return new class($this->job()) implements Abortable {
                private BackupJob $job;
                public function __construct(BackupJob $job) { $this->job = $job; }
                public function step(string $state, array $c, Budget $b): array { throw new \RuntimeException('Write failed (disk full?)'); }
                public function abort(array $cursor): void { $this->job->abort($cursor); }
                public static function committed(): array { return BackupJob::committed(); }
            };
        });
        $r = $runner->step($id, $this->budget());
        $this->assertSame(['failed', 'Write failed (disk full?)'], [$r['state'], $r['error']]);
        $this->assertFalse($this->assertCleanStore('after the failure'));
    }

    public function testAFinishedBackupClearsTheStagingFoldersOfOldRestores(): void
    {
        $staging = $this->root . '/wp-content/dosya-restore-staging';
        $old = $staging . '/' . str_repeat('a', 32);
        Fs::ensureDir($old . '/f/wp-content');
        file_put_contents($old . '/f/wp-content/shell.php', '<?php');
        touch($old, time() - 2 * 86400);
        $fresh = $staging . '/' . Staging::newName();
        Fs::ensureDir($fresh);
        $id = $this->begin();
        while (!StepRunner::isTerminal($this->jobs->get($id)['state'])) {
            $this->runner()->step($id, $this->budget());
        }
        $this->assertSame('done', $this->jobs->get($id)['state']);
        $this->assertDirectoryDoesNotExist($old);
        $this->assertDirectoryExists($fresh);
        $m = $this->store->load($this->jobs->get($id)['cursor']['id']);
        $this->assertSame([], preg_grep('/staging/', array_column($m->files, 'p')), 'nor are they part of the backup');
    }
}
