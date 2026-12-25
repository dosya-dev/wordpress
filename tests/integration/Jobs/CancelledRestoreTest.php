<?php
namespace Dosya\Backup\Tests\integration\Jobs;

use Dosya\Backup\Db\Db;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\MysqliDb;
use Dosya\Backup\Jobs\BackupJob;
use Dosya\Backup\Jobs\FixedSiteInfo;
use Dosya\Backup\Jobs\JobStore;
use Dosya\Backup\Jobs\LocalStore;
use Dosya\Backup\Jobs\RestoreJob;
use Dosya\Backup\Jobs\RestorePlan;
use Dosya\Backup\Jobs\Steppable;
use Dosya\Backup\Jobs\StepRunner;
use Dosya\Backup\Restore\MaintenanceGuard;
use Dosya\Backup\Scan\Excludes;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\integration\DbTestCase;
use Dosya\Backup\Tests\integration\Support\BreakingDb;

/**
 * A restore works in wp-content, inside the web root: when it is cancelled, nothing it put there or in the database may
 * stay behind, whatever it was doing at that moment and whoever dies on the way.
 */
final class CancelledRestoreTest extends DbTestCase
{
    private const MARKER = '<?php echo "from the backup";';
    private const DENY = ['.htaccess', 'index.php', 'web.config'];

    private string $root;
    private LocalStore $store;
    private JobStore $jobs;
    private string $backup;
    private ?MysqliDb $second = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cr-' . bin2hex(random_bytes(4));
        $this->store = new LocalStore($this->root . '-store');
        $this->put('index.php', 'SAVED INDEX');
        $this->put('wp-config.php', 'CONFIG');
        $this->put('wp-content/uploads/marker.php', self::MARKER);
        $this->put('wp-content/uploads/.htaccess', 'AddHandler application/x-httpd-php .jpg');
        $this->put('wp-content/uploads/pic.jpg', 'PIC');
        symlink('pic.jpg', $this->root . '/wp-content/uploads/link.jpg');
        $o = $this->db->ident($this->prefix . 'options');
        $this->db->exec("CREATE TABLE $o (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')");
        $this->db->exec("INSERT INTO $o (option_name, option_value) VALUES ('home', 'http://a.test'), ('active_plugins', 'a:0:{}')");
        $p = $this->db->ident($this->prefix . 'posts');
        $this->db->exec("CREATE TABLE $p (ID BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, post_content LONGTEXT)");
        $this->db->exec("INSERT INTO $p (post_content) VALUES ('one'), ('two'), ('three')");
        $this->jobs = new JobStore($this->db);
        $this->jobs->install();

        $this->backup = $this->backup();

        $this->goOnLive();
    }

    /** The site goes on after the backup, so a restore would show. */
    private function goOnLive(): void
    {
        $this->put('index.php', 'LIVE INDEX');
        unlink($this->root . '/wp-content/uploads/marker.php');
        $this->db->exec('INSERT INTO ' . $this->db->ident($this->prefix . 'posts') . " (post_content) VALUES ('four')");
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->root);
        Fs::rrmdir($this->root . '-store');
        $this->second = null;
        parent::tearDown();
    }

    private function put(string $path, string $data): void
    {
        Fs::ensureDir(dirname($this->root . '/' . $path));
        file_put_contents($this->root . '/' . $path, $data);
    }

    private function guard(): MaintenanceGuard
    {
        return new MaintenanceGuard($this->root . '/wp-content/mu-plugins', $this->root . '/wp-content');
    }

    private function site(): FixedSiteInfo
    {
        return new FixedSiteInfo(['home' => 'http://a.test', 'abspath' => $this->root, 'content_dir' => $this->root . '/wp-content', 'prefix' => $this->prefix]);
    }

    private function make(array $job, Db $db): Steppable
    {
        return $job['kind'] === 'backup'
            ? new BackupJob($db, $this->store, $this->site(), new Excludes(Excludes::defaults()))
            : new RestoreJob($db, $this->store, $this->site(), $this->guard(), function (): array { return ['status' => 200, 'body' => '<html>ok</html>']; });
    }

    /** The plugin as one request sees it: its own database connection, its own runner. */
    private function runner(?Db $db = null): StepRunner
    {
        $db = $db ?? $this->db;
        return new StepRunner($db, new JobStore($db), function (array $job) use ($db): Steppable { return $this->make($job, $db); });
    }

    /** Another request at the same time. */
    private function otherRequest(): StepRunner
    {
        return $this->runner($this->second());
    }

    private function second(): MysqliDb
    {
        return $this->second ?? ($this->second = $this->connect($this->prefix));
    }

    private function step(string $id): array
    {
        $tick = 0.0;
        $clock = function () use (&$tick): float { $tick += 1.0; return $tick; };
        return $this->runner()->step($id, new Budget(3.5, 0, $clock));
    }

    private function finish(string $id): array
    {
        for ($i = 0; $i < 500; $i++) {
            $r = $this->step($id);
            if (StepRunner::isTerminal($r['state'])) {
                return $r;
            }
        }
        $this->fail('the job did not end');
    }

    private function backup(): string
    {
        $r = $this->finish($this->jobs->create('backup', BackupJob::initialCursor('full')));
        $this->assertSame('done', $r['state'], (string) $r['error']);
        return $r['result']['backup_id'];
    }

    private function until(string $id, string $state): void
    {
        for ($i = 0; $i < 500 && $this->jobs->get($id)['state'] !== $state; $i++) {
            $this->assertFalse(StepRunner::isTerminal($this->step($id)['state']), 'the job ended before ' . $state);
        }
        $this->assertSame($state, $this->jobs->get($id)['state']);
    }

    private function startRestore(array $opts = []): string
    {
        return $this->jobs->create('restore', RestoreJob::initialCursor(RestorePlan::build($this->store->load($this->backup), $this->site(), $opts + ['snapshot' => false])));
    }

    private function stagingRoot(): string
    {
        return $this->root . '/wp-content/dosya-restore-staging';
    }

    /** Everything below the staging root, apart from the files that keep web servers out of it. @return string[] */
    private function staged(): array
    {
        $out = [];
        if (is_dir($this->stagingRoot())) {
            $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->stagingRoot(), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($all as $f) {
                $out[] = substr($f->getPathname(), strlen($this->stagingRoot()) + 1);
            }
        }
        sort($out);
        return array_values(array_diff($out, self::DENY));
    }

    /** @return string[] this site's staged tables that exist */
    private function shadows(): array
    {
        $mine = [DbImporter::shadowName($this->prefix . 'options'), DbImporter::shadowName($this->prefix . 'posts')];
        return array_values(array_intersect(array_map(function (array $r): string { return (string) array_values($r)[0]; }, $this->db->rows('SHOW TABLES')), $mine));
    }

    private function rowsOf(string $table): string
    {
        return (string) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->ident($this->prefix . $table));
    }

    private function assertNothingLeft(string $when): void
    {
        $this->assertSame([], $this->staged(), 'staged files, ' . $when);
        $this->assertSame([], $this->shadows(), 'staged tables, ' . $when);
        $this->assertFileDoesNotExist($this->guard()->muPluginPath(), $when);
        $this->assertFileDoesNotExist($this->guard()->lockPath(), $when);
        $this->assertSame('LIVE INDEX', file_get_contents($this->root . '/index.php'), $when);
        $this->assertFileDoesNotExist($this->root . '/wp-content/uploads/marker.php', $when);
        $this->assertSame('4', $this->rowsOf('posts'), $when);
    }

    public function testACancelledRestoreLeavesNoFileOfTheBackupInTheWebRoot(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $contents = array_map(function (string $f): string {
            return is_file($this->stagingRoot() . '/' . $f) ? (string) file_get_contents($this->stagingRoot() . '/' . $f) : '';
        }, $this->staged());
        $this->assertContains(self::MARKER, $contents, 'the marker is staged');
        $this->assertCount(2, $this->shadows());
        $this->assertFileExists($this->guard()->lockPath());

        $this->assertTrue($this->runner()->cancel($id));

        $this->assertSame('cancelled', $this->jobs->get($id)['state']);
        $this->assertNothingLeft('after the cancel');
        // the scheduler still has a step of this job in its queue
        $this->assertSame('cancelled', $this->step($id)['state']);
        $this->assertNothingLeft('after a late step');
    }

    public function testStagedFilesHaveNoNameAWebServerRuns(): void
    {
        foreach (['shell.phtml', 'a.PHP', 'b.php7', 'c.phar', '.user.ini', 'image.php.jpg', 'dir.php/inner.txt'] as $name) {
            $this->put('wp-content/uploads/' . $name, self::MARKER);
        }
        $this->backup = $this->backup();
        $id = $this->startRestore();
        $this->until($id, 'db_import');

        $staged = $this->staged();
        $this->assertCount(14, $staged, 'the folder, one for the first thousand files, ten files and two lists');
        $folder = array_shift($staged);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $folder);
        $this->assertNotSame($this->backup, $folder, 'the backup id is shown in the page and in URLs');
        foreach ($staged as $f) {
            $this->assertMatchesRegularExpression('/^' . $folder . '\/(0(\/\d+\.part)?|links\.jsonl|dirs\.jsonl)$/', $f);
        }
        foreach (self::DENY as $f) {
            $this->assertFileEquals($this->root . '-store/' . $f, $this->stagingRoot() . '/' . $f, 'the same files that guard the backups');
        }
        $this->assertSame('done', $this->finish($id)['state']);
        $this->assertSame(self::MARKER, file_get_contents($this->root . '/wp-content/uploads/dir.php/inner.txt'));
        $this->assertSame([], $this->staged());
    }

    public function testTwoRestoresOfOneBackupDoNotShareAFolder(): void
    {
        $seen = [];
        for ($i = 0; $i < 2; $i++) {
            $id = $this->startRestore();
            $this->until($id, 'db_import');
            $seen[] = $this->staged()[0];
            $this->runner()->cancel($id);
        }
        $this->assertNotSame($seen[0], $seen[1]);
    }

    /** Two made in the same second look equally new to the retention, which then removes either. */
    private function dropSafetyCopies(): void
    {
        foreach ($this->store->list() as $b) {
            if ($b['label'] === LocalStore::SNAPSHOT_LABEL) {
                $this->store->delete($b['id']);
            }
        }
    }

    /** @return int how many steps a restore takes before it begins to replace the site */
    private function stepsBeforeTheSiteChanges(): int
    {
        $id = $this->startRestore(['snapshot' => true]);
        for ($n = 0; $this->jobs->get($id)['state'] !== 'files_move'; $n++) {
            $this->assertFalse(StepRunner::isTerminal($this->runner()->step($id, Budget::unlimited())['state']));
        }
        // it can only finish now, so take away by hand what it made
        $this->db->exec('DELETE FROM ' . $this->db->ident($this->prefix . 'dosya_jobs') . " WHERE kind = 'restore'");
        Fs::rrmdir($this->stagingRoot());
        $this->guard()->remove();
        foreach ($this->shadows() as $t) {
            $this->db->exec('DROP TABLE ' . $this->db->ident($t));
        }
        $this->dropSafetyCopies();
        $this->assertGreaterThan(6, $n);
        return $n;
    }

    public function testACancelAfterAnyStepLeavesNothingBehind(): void
    {
        $steps = $this->stepsBeforeTheSiteChanges();
        for ($n = 0; $n < $steps; $n++) {
            $id = $this->startRestore(['snapshot' => true]);
            for ($i = 0; $i < $n; $i++) {
                $this->runner()->step($id, Budget::unlimited());
            }
            $when = 'after step ' . $n . ', in state ' . $this->jobs->get($id)['state'];
            $this->assertTrue($this->runner()->cancel($id), $when);
            $this->assertNothingLeft($when);
            $this->dropSafetyCopies();
        }
    }

    public function testACancelDuringAnyStepIsCleanedUpByThatStep(): void
    {
        $steps = $this->stepsBeforeTheSiteChanges();
        for ($n = 0; $n < $steps; $n++) {
            $id = $this->startRestore(['snapshot' => true]);
            for ($i = 0; $i < $n; $i++) {
                $this->runner()->step($id, Budget::unlimited());
            }
            $when = 'during step ' . ($n + 1) . ', in state ' . $this->jobs->get($id)['state'];
            // the runner holds the job and has read its state when the other request cancels it
            $cancelled = false;
            $runner = new StepRunner($this->db, $this->jobs, function (array $job) use (&$cancelled, $id, $when): Steppable {
                if (!$cancelled) {
                    $cancelled = true;
                    $this->assertTrue($this->otherRequest()->cancel($id, false, 0), $when);
                }
                return $this->make($job, $this->db);
            });
            $this->assertSame('cancelled', $runner->step($id, Budget::unlimited())['state'], $when);
            $this->assertTrue($cancelled);
            $this->assertNothingLeft($when);
            $this->dropSafetyCopies();
        }
    }

    /** The process that ran the step was killed: what it made is there, but nothing was saved about it. */
    public function testACancelAfterAStepThatWasKilledLeavesNothingBehind(): void
    {
        $steps = $this->stepsBeforeTheSiteChanges();
        for ($n = 0; $n < $steps; $n++) {
            $id = $this->startRestore(['snapshot' => true]);
            for ($i = 0; $i < $n; $i++) {
                $this->runner()->step($id, Budget::unlimited());
            }
            $job = $this->jobs->get($id);
            $this->make($job, $this->db)->step($job['state'], $job['cursor'], Budget::unlimited());
            $this->assertTrue($this->runner()->cancel($id));
            $this->assertNothingLeft('after step ' . ($n + 1) . ' was killed, in state ' . $job['state']);
            $this->dropSafetyCopies();
        }
    }

    public function testACancelWhoseRequestDiedIsFinishedByTheNextStep(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $this->jobs->cancel($id); // and nothing after it
        $this->assertNotSame([], $this->staged());
        $this->assertSame('cancelled', $this->step($id)['state']);
        $this->assertNothingLeft('after the next step');
    }

    public function testACancelWhoseRequestDiedIsFinishedByCancellingAgain(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $this->jobs->cancel($id);
        $this->assertFalse($this->runner()->cancel($id), 'it was cancelled before');
        $this->assertNothingLeft('after the second cancel');
    }

    public function testACancelWhoseRequestDiedIsFinishedBeforeTheNextJobStarts(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $this->jobs->cancel($id);
        $this->assertTrue($this->runner()->settle());
        $this->assertNothingLeft('after the next job asked for the way to be cleared');
    }

    public function testNothingStartsWhileAStepOfACancelledRestoreStillRuns(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $this->second()->value("SELECT GET_LOCK('dosya_job_$id', 0)");
        $this->assertTrue($this->runner()->cancel($id, false, 0));
        $this->assertFalse($this->runner()->settle());
        $this->assertNotSame([], $this->staged(), 'the step may still read and write there');
        $this->second()->value("SELECT RELEASE_LOCK('dosya_job_$id')");
        $this->assertTrue($this->runner()->settle());
        $this->assertNothingLeft('once the step has ended');
    }

    public function testCancellingTwiceDoesNoHarm(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $this->assertTrue($this->runner()->cancel($id));
        $this->assertFalse($this->runner()->cancel($id));
        $this->assertNothingLeft('after the second cancel');
        $this->assertFalse($this->runner()->cancel(str_repeat('0', 32)), 'a job nobody knows');
        // a new restore of the same backup is not in the way of the old one, nor the other way round
        $again = $this->startRestore();
        $this->until($again, 'db_transform');
        $before = $this->staged();
        $this->assertFalse($this->runner()->cancel($id));
        $this->assertSame('cancelled', $this->step($id)['state']);
        $this->assertSame($before, $this->staged());
        $this->assertSame('done', $this->finish($again)['state']);
        $this->assertSame('3', $this->rowsOf('posts'));
    }

    /** Half of the files and tables of a backup are worse than all of them: from here on the restore finishes. */
    public function testARestoreThatIsReplacingTheSiteCanNoLongerBeCancelled(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'files_move');
        $refused = [];
        for ($i = 0; $i < 200 && ($state = $this->jobs->get($id)['state']) !== 'done'; $i++) {
            try {
                $this->runner()->cancel($id);
                $this->fail('cancelled in state ' . $state);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('would leave the site half restored', $e->getMessage());
                $refused[$state] = true;
            }
            $this->assertSame($state, $this->jobs->get($id)['state']);
            $this->step($id);
        }
        $this->assertSame(['files_move', 'db_swap', 'finalize', 'health', 'cleanup'], array_keys($refused));
        $this->assertSame('SAVED INDEX', file_get_contents($this->root . '/index.php'));
        $this->assertSame(self::MARKER, file_get_contents($this->root . '/wp-content/uploads/marker.php'));
        $this->assertSame('3', $this->rowsOf('posts'));
        $this->assertSame([], $this->staged());
        $this->assertSame([], $this->shadows());
        $this->assertFalse($this->runner()->cancel($id), 'it is done');
        $this->assertSame('done', $this->jobs->get($id)['state']);
    }

    public function testACancelWhileTheSiteIsBeingReplacedIsRefusedDuringAStepToo(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'files_move');
        $this->second()->value("SELECT GET_LOCK('dosya_job_$id', 0)");
        try {
            $this->runner()->cancel($id, false, 0);
            $this->fail('cancelled while the files move');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('would leave the site half restored', $e->getMessage());
        }
        $this->second()->value("SELECT RELEASE_LOCK('dosya_job_$id')");
        $this->assertSame('done', $this->finish($id)['state']);
    }

    /** Its steps die one after the other (a host that kills them): without a way out no other job could ever start. */
    public function testAStuckRestoreCanBeForcedToEnd(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'files_move');
        $this->assertTrue($this->runner()->cancel($id, true));
        $this->assertSame('cancelled', $this->jobs->get($id)['state']);
        $this->assertNothingLeft('after the cancel');
        $this->assertNull($this->jobs->active());
    }

    /** The tables are in place, only the cursor that says so was lost: they stay, and the replaced ones too. */
    public function testForcingARestoreToEndAfterItsTablesWereSwappedKeepsThem(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_swap');
        $before = $this->jobs->get($id)['cursor'];
        $this->step($id);
        $this->jobs->save($id, 'db_swap', $before, null, null);
        $this->assertTrue($this->runner()->cancel($id, true));
        $this->assertSame('3', $this->rowsOf('posts'));
        $this->assertSame([], $this->staged());
        $this->assertSame([], $this->shadows());
        $this->assertFileDoesNotExist($this->guard()->lockPath());
        $this->assertCount(1, $this->db->rows('SHOW TABLES LIKE ' . $this->db->quote(DbImporter::oldName($this->prefix . 'posts'))));
    }

    public function testASafetyCopyThatWasNotFinishedIsRemovedAndAFinishedOneStays(): void
    {
        $id = $this->startRestore(['snapshot' => true]);
        while (!isset($this->jobs->get($id)['cursor']['snap']['vs'])) {
            $this->step($id);
        }
        $part = $this->jobs->get($id)['cursor']['snap']['id'];
        $this->assertDirectoryExists($this->store->backupDir($part));
        $this->assertTrue($this->runner()->cancel($id));
        $this->assertDirectoryDoesNotExist($this->store->backupDir($part));

        $id = $this->startRestore(['snapshot' => true]);
        $this->until($id, 'db_import');
        $whole = $this->jobs->get($id)['cursor']['snapshot_id'];
        $this->assertTrue($this->runner()->cancel($id));
        $this->assertContains($whole, array_column($this->store->list(), 'id'));
        $this->assertContains($this->backup, array_column($this->store->list(), 'id'));
    }

    /** The job is seen to again once whatever was in the way is gone. */
    public function testOneThingThatCannotBeRemovedDoesNotKeepTheOthers(): void
    {
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $cursor = $this->jobs->get($id)['cursor'];
        $this->jobs->save($id, 'db_transform', ['staging' => 'a name we refuse'] + $cursor, null, null);
        $this->assertTrue($this->runner()->cancel($id));
        $this->assertNotSame([], $this->staged());
        $this->assertSame([], $this->shadows());
        $this->assertFileDoesNotExist($this->guard()->lockPath());
        $this->assertTrue(JobStore::leftBehind($this->jobs->get($id)));

        $this->db->exec('UPDATE ' . $this->db->ident($this->prefix . 'dosya_jobs') . ' SET cursor_json = ' . $this->db->quote(json_encode($cursor, JSON_THROW_ON_ERROR))
            . ' WHERE id = ' . $this->db->quote($id));
        $this->assertTrue($this->runner()->settle());
        $this->assertNothingLeft('after the second try');
        $this->assertFalse(JobStore::leftBehind($this->jobs->get($id)));
    }

    public function testStagedTablesOfAnotherSiteStay(): void
    {
        $theirs = DbImporter::shadowName('another_posts');
        $this->db->exec('CREATE TABLE ' . $this->db->ident($theirs) . ' (id INT)');
        $id = $this->startRestore();
        $this->until($id, 'db_transform');
        $this->assertTrue($this->runner()->cancel($id));
        $this->assertTrue($this->runner()->settle());
        $this->assertNothingLeft('after the cancel');
        $this->assertCount(1, $this->db->rows('SHOW TABLES LIKE ' . $this->db->quote(str_replace('_', '\\_', $theirs))));

        // the row of such a job can come here with a database that was moved: its tables are not this site's
        $c = RestoreJob::initialCursor(RestorePlan::build($this->store->load($this->backup), $this->site(), []));
        $c['plan']['new']['prefix'] = 'another_';
        $c['imp'] = ['tables' => [['old' => 'x_posts', 'new' => 'another_posts', 'shadow' => $theirs]], 'swapped' => null];
        $moved = $this->jobs->create('restore', $c);
        $this->jobs->cancel($moved);
        $this->assertTrue($this->runner()->settle());
        $this->assertCount(1, $this->db->rows('SHOW TABLES LIKE ' . $this->db->quote(str_replace('_', '\\_', $theirs))));
    }

    /** What the cancel of an earlier version left: the job's row, real names in a folder called after the backup, staged tables. */
    public function testLeftoversOfAnEarlierVersionAreRemovedBeforeTheNextJob(): void
    {
        $plan = RestorePlan::build($this->store->load($this->backup), $this->site(), ['snapshot' => false]);
        $this->put('wp-content/dosya-restore-staging/' . $this->backup . '/f/wp-content/uploads/marker.php', self::MARKER);
        $this->put('wp-content/dosya-restore-staging/' . $this->backup . '/links.jsonl', '');
        $tables = [];
        foreach (['options', 'posts'] as $t) {
            $tables[] = ['old' => $this->prefix . $t, 'new' => $this->prefix . $t, 'shadow' => DbImporter::shadowName($this->prefix . $t), 'schema' => [], 'parts' => []];
            $this->db->exec('CREATE TABLE ' . $this->db->ident(DbImporter::shadowName($this->prefix . $t)) . ' (id INT)');
        }
        $id = $this->jobs->create('restore', ['plan' => $plan, 'warnings' => [], 'progress' => ['phase' => 'db_transform'],
            'fr' => ['i' => 9, 'blk' => 0, 'links' => 0, 'done' => true, 'mi' => 0, 'links_done' => false, 'moved' => false],
            'imp' => ['tables' => $tables, 'swapped' => null]]);
        $this->jobs->cancel($id);
        $unknown = $this->jobs->create('restore', ['progress' => ['phase' => 'files_fetch']]);
        $this->jobs->cancel($unknown);

        $this->assertTrue($this->runner()->settle());
        $this->assertNothingLeft('after the next job asked for the way to be cleared');
        $this->assertSame($this->backup, $this->jobs->get($id)['cursor']['plan']['backup_id'], 'the page still says what was restored');
    }

    /** The plugin was updated while a restore ran: the files wait where the earlier version put them. */
    public function testARestoreBegunByAnEarlierVersionFindsItsFiles(): void
    {
        $plan = RestorePlan::build($this->store->load($this->backup), $this->site(), ['snapshot' => false]);
        $old = $this->stagingRoot() . '/' . $this->backup;
        foreach (['index.php' => 'SAVED INDEX', 'wp-content/uploads/marker.php' => self::MARKER, 'wp-content/uploads/.htaccess' => 'x', 'wp-content/uploads/pic.jpg' => 'PIC'] as $p => $data) {
            $this->put('wp-content/dosya-restore-staging/' . $this->backup . '/f/' . $p, $data);
        }
        file_put_contents($old . '/links.jsonl', $link = '{"p":"wp-content/uploads/link.jpg","l":{"p":"pic.jpg"}}' . "\n");
        $files = count($this->store->load($this->backup)->files);
        $id = $this->jobs->create('restore', ['plan' => $plan, 'warnings' => [], 'progress' => ['phase' => 'db_import'],
            'fr' => ['i' => $files, 'blk' => 0, 'links' => strlen($link), 'done' => true, 'mi' => 0, 'links_done' => false, 'moved' => false]]);
        $this->jobs->save($id, 'db_import', $this->jobs->get($id)['cursor'], null, null);

        $r = $this->finish($id);
        $this->assertSame('done', $r['state'], (string) $r['error']);
        $this->assertSame([], $r['result']['warnings']);
        $this->assertSame('SAVED INDEX', file_get_contents($this->root . '/index.php'));
        $this->assertSame(self::MARKER, file_get_contents($this->root . '/wp-content/uploads/marker.php'));
        $this->assertSame('pic.jpg', readlink($this->root . '/wp-content/uploads/link.jpg'));
        $this->assertSame('3', $this->rowsOf('posts'));
        $this->assertSame([], $this->staged());
    }

    /** The same update, half way through the staging: the rest of the files goes where the first ones are. */
    public function testARestoreBegunByAnEarlierVersionGoesOnStagingWhereItWas(): void
    {
        $plan = RestorePlan::build($this->store->load($this->backup), $this->site(), ['snapshot' => false]);
        $files = $this->store->load($this->backup)->files;
        $at = array_search('wp-content/uploads/marker.php', array_column($files, 'p'), true);
        $this->assertGreaterThan(0, $at);
        $this->put('wp-content/dosya-restore-staging/' . $this->backup . '/f/index.php', 'SAVED INDEX');
        $this->put('wp-content/dosya-restore-staging/' . $this->backup . '/links.jsonl', '');
        $id = $this->jobs->create('restore', []);
        $this->jobs->save($id, 'files_fetch', ['plan' => $plan, 'warnings' => [], 'progress' => ['phase' => 'files_fetch'],
            'fr' => ['i' => $at, 'blk' => 0, 'links' => 0, 'done' => false, 'mi' => 0, 'links_done' => false, 'moved' => false]], null, null);
        $this->until($id, 'db_import');
        $this->assertSame(self::MARKER, file_get_contents($this->stagingRoot() . '/' . $this->backup . '/f/wp-content/uploads/marker.php'));
        $r = $this->finish($id);
        $this->assertSame('done', $r['state'], (string) $r['error']);
        $this->assertSame(self::MARKER, file_get_contents($this->root . '/wp-content/uploads/marker.php'));
        $this->assertSame([], $this->staged());
    }

    /** It has staged the same files and tables as one that is cancelled, and here cannot even read what they were. */
    public function testARestoreThatFailsLeavesNothingBehind(): void
    {
        foreach (['files_fetch' => 2, 'db_import' => 2, 'db_transform' => 0, 'files_move' => 0] as $state => $steps) {
            $this->put('wp-content/uploads/marker.php', self::MARKER);
            $this->backup = $this->backup();
            unlink($this->root . '/wp-content/uploads/marker.php');
            $id = $this->startRestore();
            $this->until($id, $state);
            for ($i = 0; $i < $steps; $i++) {
                $this->step($id);
            }
            $this->assertSame($state, $this->jobs->get($id)['state']);
            $this->assertNotSame([], preg_grep('/\.part$/', $this->staged()), $state);
            $this->store->delete($this->backup);
            $r = $this->finish($id);
            $this->assertSame('failed', $r['state'], $state);
            $this->assertNotSame('', (string) $r['error']);
            $this->assertNothingLeft('failed in ' . $state);
        }
    }

    /**
     * The server closes the connection at some statement. The job cannot even be marked as failed then: it goes on from
     * where it was, in a later request, and needs all it had staged.
     */
    public function testARestoreWhoseConnectionBreaksGoesOnWithEverythingItHadStaged(): void
    {
        $states = [];
        for ($n = 0, $broke = true; $broke; $n += 4) {
            $id = $this->startRestore(['snapshot' => true]);
            $db = BreakingDb::open($this->prefix);
            $db->breakAfter($n, $this->db);
            $when = 'whole';
            try {
                do {
                    $r = @$this->runner($db)->step($id, Budget::unlimited());
                } while (!StepRunner::isTerminal($r['state']));
                $broke = false;
            } catch (DbException $e) {
                $state = $this->jobs->get($id)['state'];
                $states[$state] = true;
                $when = 'broken at statement ' . $n . ', in state ' . $state;
                // the server gives the job's lock back when it is done with the old connection
                $this->assertSame('1', (string) $this->db->value("SELECT GET_LOCK('dosya_job_$id', 10)"), $when);
                $this->db->value("SELECT RELEASE_LOCK('dosya_job_$id')");
                $r = $this->finish($id);
            }
            $this->assertSame('done', $r['state'], $when . ': ' . $r['error']);
            $this->assertSame([], $r['result']['warnings'], $when);
            $this->assertSame('SAVED INDEX', file_get_contents($this->root . '/index.php'), $when);
            $this->assertSame(self::MARKER, @file_get_contents($this->root . '/wp-content/uploads/marker.php'), $when);
            $this->assertSame('3', $this->rowsOf('posts'), $when);
            $this->assertSame([], $this->staged(), $when);
            $this->assertSame([], $this->shadows(), $when);
            $this->assertFileDoesNotExist($this->guard()->lockPath(), $when);
            $this->goOnLive();
            $this->dropSafetyCopies();
        }
        // the last break falls behind the last state, when the job is done already
        $this->assertSame(['queued', 'snapshot', 'files_fetch', 'db_import', 'db_transform', 'files_move', 'db_swap', 'finalize', 'health', 'cleanup'],
            array_values(array_diff(array_keys($states), ['done'])));
    }

    /** Someone emptied the folder: the tables of the backup over the files of today would be worse than no restore. */
    public function testARestoreWhoseStagedFilesAreGoneStopsBeforeTheSiteChanges(): void
    {
        $this->put('wp-content/uploads/marker.php', self::MARKER);
        unlink($this->root . '/wp-content/uploads/link.jpg');
        $this->backup = $this->backup();
        $this->goOnLive();
        $this->db->exec('DELETE FROM ' . $this->db->ident($this->prefix . 'posts') . " WHERE post_content = 'four' LIMIT 1");
        $id = $this->startRestore();
        $this->until($id, 'files_move');
        Fs::rrmdir($this->stagingRoot());
        $r = $this->finish($id);
        $this->assertSame('failed', $r['state']);
        $this->assertStringContainsString('so nothing was restored', (string) $r['error']);
        $this->assertNothingLeft('after the failure');
    }

    public function testCleaningUpAnOldRestoreNeverTouchesTheOneThatRuns(): void
    {
        $old = $this->startRestore();
        $this->until($old, 'db_transform');
        $this->jobs->cancel($old);
        // as if both had been started in the same second
        $new = $this->startRestore();
        $this->until($new, 'db_transform');
        $before = [$this->staged(), $this->shadows()];
        $this->step($old);
        $this->assertFalse($this->runner()->cancel($old));
        $this->assertSame($before, [$this->staged(), $this->shadows()]);
        $this->assertFileExists($this->guard()->lockPath());
        $this->assertSame('done', $this->finish($new)['state']);
        $this->assertTrue($this->runner()->settle());
        $this->assertSame([], $this->staged(), 'and once it is done the old one is removed');
        $this->assertSame('3', $this->rowsOf('posts'));
    }
}
