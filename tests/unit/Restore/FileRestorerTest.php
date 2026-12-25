<?php
namespace Dosya\Backup\Tests\unit\Restore;

use Dosya\Backup\Archive\Format;
use Dosya\Backup\Jobs\RestorePlan;
use Dosya\Backup\Restore\FileRestorer;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\unit\Support\ArchiveFixture;
use PHPUnit\Framework\TestCase;

final class FileRestorerTest extends TestCase
{
    private string $tmp;
    private string $root;
    private string $outside;
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/fr-' . bin2hex(random_bytes(4));
        $this->root = $this->tmp . '/site';
        $this->outside = $this->tmp . '/outside';
        mkdir($this->root, 0777, true);
        mkdir($this->outside, 0777, true);
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->tmp);
    }

    private function restore(array $entries, ?callable $selects = null, ?Budget $budget = null): void
    {
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', $entries);
        $fr = new FileRestorer($this->root, $this->root . '/wp-content/dosya-restore-staging/j1', $m, $reader,
            $selects ?? function (): bool { return true; });
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = FileRestorer::start();
        for ($i = 0; $i < 10000 && empty($c['done']); $i++) {
            $c = $fr->fetch($c, $budget ?? Budget::unlimited(), $warn);
            $c = json_decode(json_encode($c, JSON_THROW_ON_ERROR), true);
        }
        for ($i = 0; $i < 10000 && empty($c['moved']); $i++) {
            $c = $fr->move($c, $budget ?? Budget::unlimited(), $warn);
        }
        $fr->cleanup();
    }

    public function testRestoresFilesByteExactAcrossTinySteps(): void
    {
        $big = random_bytes(10 * 1024 + 3);
        $t = 0.0;
        $clock = function () use (&$t): float { $t += 1.0; return $t; };
        $this->restore([
            'wp-content' => ['t' => Format::TYPE_DIR],
            'wp-content/big.bin' => ['t' => Format::TYPE_FILE, 'data' => $big, 'mt' => 1600000000],
            "wp-content/caf\xE9.txt" => ['t' => Format::TYPE_FILE, 'data' => 'x'],
            'empty.txt' => ['t' => Format::TYPE_FILE, 'data' => ''],
        ], null, new Budget(1.5, 0, $clock));
        $this->assertSame($big, file_get_contents($this->root . '/wp-content/big.bin'));
        $this->assertSame(1600000000, filemtime($this->root . '/wp-content/big.bin'));
        $this->assertSame('x', file_get_contents($this->root . "/wp-content/caf\xE9.txt"));
        $this->assertSame('', file_get_contents($this->root . '/empty.txt'));
        $this->assertDirectoryDoesNotExist($this->root . '/wp-content/dosya-restore-staging/j1');
    }

    public function testSelectorIsHonoured(): void
    {
        file_put_contents($this->root . '/wp-config.php', 'TARGET CONFIG');
        $this->restore([
            'wp-config.php' => ['t' => Format::TYPE_FILE, 'data' => 'SOURCE CONFIG'],
            'index.php' => ['t' => Format::TYPE_FILE, 'data' => 'idx'],
        ], function (string $path): bool { return $path !== 'wp-config.php'; });
        $this->assertSame('TARGET CONFIG', file_get_contents($this->root . '/wp-config.php'));
        $this->assertSame('idx', file_get_contents($this->root . '/index.php'));
    }

    /** "./wp-config.php" passed the protected list and was then resolved onto wp-config.php. */
    public function testNoncanonicalAliasesOfProtectedPathsDoNotOverwriteThem(): void
    {
        file_put_contents($this->root . '/wp-config.php', 'TARGET CONFIG');
        mkdir($this->root . '/wp-content/mu-plugins', 0777, true);
        file_put_contents($this->root . '/wp-content/mu-plugins/dosya-restore-guard.php', 'TARGET GUARD');
        $aliases = ['./wp-config.php', '.\\wp-config.php', './/wp-config.php', 'foo/../wp-config.php', 'a/b/../../wp-config.php',
            './wp-content/mu-plugins/dosya-restore-guard.php', 'wp-content//mu-plugins/dosya-restore-guard.php'];
        $entries = ['wp-content' => ['t' => Format::TYPE_DIR], 'index.php' => ['t' => Format::TYPE_FILE, 'data' => 'idx']];
        foreach ($aliases as $a) {
            $entries[$a] = ['t' => Format::TYPE_FILE, 'data' => 'EVIL'];
        }
        $this->restore($entries, RestorePlan::selector(['scope' => 'full', 'protected' => RestorePlan::ALWAYS_PROTECTED, 'paths' => null]));
        $this->assertSame('TARGET CONFIG', file_get_contents($this->root . '/wp-config.php'));
        $this->assertSame('TARGET GUARD', file_get_contents($this->root . '/wp-content/mu-plugins/dosya-restore-guard.php'));
        $this->assertSame('idx', file_get_contents($this->root . '/index.php'));
        $this->assertFileDoesNotExist($this->root . '/foo');
        $all = implode("\n", $this->warnings);
        foreach ($aliases as $a) {
            $this->assertStringContainsString('Skipped unsafe path ' . $a, $all);
        }
        $this->assertCount(count($aliases), $this->warnings);
    }

    public function testCaseVariantOfProtectedPathIsNotRestored(): void
    {
        file_put_contents($this->root . '/wp-config.php', 'TARGET CONFIG');
        $this->restore([
            'WP-CONFIG.PHP' => ['t' => Format::TYPE_FILE, 'data' => 'EVIL'],
            'wp-content/uploads/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'a'],
        ], RestorePlan::selector(['scope' => 'full', 'protected' => RestorePlan::ALWAYS_PROTECTED, 'paths' => null]));
        $this->assertSame('TARGET CONFIG', file_get_contents($this->root . '/wp-config.php'));
        clearstatcache();
        $this->assertTrue(!is_file($this->root . '/WP-CONFIG.PHP') || file_get_contents($this->root . '/WP-CONFIG.PHP') === 'TARGET CONFIG');
        $this->assertSame('a', file_get_contents($this->root . '/wp-content/uploads/a.txt'));
    }

    public function testArchivedSymlinkCannotRedirectLaterFiles(): void
    {
        $this->restore([
            'evil' => ['t' => Format::TYPE_SYMLINK, 'data' => $this->outside],
            'evil/pwned.txt' => ['t' => Format::TYPE_FILE, 'data' => 'gotcha'],
            'ok-link' => ['t' => Format::TYPE_SYMLINK, 'data' => 'index.php'],
            'index.php' => ['t' => Format::TYPE_FILE, 'data' => 'i'],
        ]);
        $this->assertFileDoesNotExist($this->outside . '/pwned.txt');
        $this->assertFalse(is_link($this->root . '/evil'));
        $this->assertSame('index.php', readlink($this->root . '/ok-link'));
        $this->assertNotEmpty($this->warnings);
    }

    public function testExistingSymlinkPointingOutsideIsNotWrittenThrough(): void
    {
        symlink($this->outside, $this->root . '/up');
        $this->restore(['up/x.txt' => ['t' => Format::TYPE_FILE, 'data' => 'nope']]);
        $this->assertFileDoesNotExist($this->outside . '/x.txt');
        $this->assertStringContainsString('up/x.txt', implode("\n", $this->warnings));
    }

    public function testLoneSymlinkToOutsideIsRefused(): void
    {
        $this->restore([
            'bad' => ['t' => Format::TYPE_SYMLINK, 'data' => $this->outside],
            'bad2' => ['t' => Format::TYPE_SYMLINK, 'data' => '../../outside'],
        ]);
        $this->assertFalse(is_link($this->root . '/bad'));
        $this->assertFalse(is_link($this->root . '/bad2'));
        $all = implode("\n", $this->warnings);
        $this->assertStringContainsString('bad', $all);
        $this->assertStringContainsString('bad2', $all);
        $this->assertCount(2, $this->warnings);
    }

    public function testChainedSymlinksCannotEscape(): void
    {
        $this->restore([
            'x' => ['t' => Format::TYPE_SYMLINK, 'data' => '.'],
            'y' => ['t' => Format::TYPE_SYMLINK, 'data' => 'x/x/../../escape.txt'],
        ]);
        $this->assertTrue(is_link($this->root . '/x'));
        $this->assertFalse(is_link($this->root . '/y'));
        $this->assertFileDoesNotExist($this->tmp . '/escape.txt');
        $this->assertNotEmpty($this->warnings);
    }

    public function testAbsoluteInsideAndDanglingInsideTargetsAreAccepted(): void
    {
        $abs = (string) realpath($this->root) . '/index.php';
        $this->restore([
            'abs' => ['t' => Format::TYPE_SYMLINK, 'data' => $abs],
            'dangling' => ['t' => Format::TYPE_SYMLINK, 'data' => 'nowhere.txt'],
            'index.php' => ['t' => Format::TYPE_FILE, 'data' => 'i'],
        ]);
        $this->assertSame($abs, readlink($this->root . '/abs'));
        $this->assertSame('nowhere.txt', readlink($this->root . '/dangling'));
        $this->assertSame([], $this->warnings);
    }

    public function testExistingDirectorySymlinkIsKept(): void
    {
        mkdir($this->root . '/real-uploads');
        mkdir($this->root . '/wp-content');
        symlink($this->root . '/real-uploads', $this->root . '/wp-content/uploads');
        $this->restore([
            'wp-content/uploads' => ['t' => Format::TYPE_DIR],
            'wp-content/uploads/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'AAA'],
        ]);
        $this->assertTrue(is_link($this->root . '/wp-content/uploads'));
        $this->assertSame('AAA', file_get_contents($this->root . '/real-uploads/a.txt'));
        $this->assertStringContainsString('Kept existing link', implode("\n", $this->warnings));
    }

    public function testUnsafePathIsSkippedNotFatal(): void
    {
        $this->restore([
            '../escape.txt' => ['t' => Format::TYPE_FILE, 'data' => 'bad'],
            'ok.txt' => ['t' => Format::TYPE_FILE, 'data' => 'ok'],
        ]);
        $this->assertSame('ok', file_get_contents($this->root . '/ok.txt'));
        $this->assertFileDoesNotExist($this->tmp . '/escape.txt');
        $this->assertStringContainsString('../escape.txt', implode("\n", $this->warnings));
    }

    public function testLinkOrderCannotEscape(): void
    {
        file_put_contents($this->tmp . '/escape.txt', 'secret');
        $this->restore([
            'a' => ['t' => Format::TYPE_SYMLINK, 'data' => 'b/../escape.txt'],
            'b' => ['t' => Format::TYPE_SYMLINK, 'data' => '.'],
        ]);
        $this->assertFalse(is_link($this->root . '/a'));
        $this->assertTrue(is_link($this->root . '/b'));
        $this->assertMatchesRegularExpression('/\ba\b/', implode("\n", $this->warnings));
    }

    private function restoreProtected(array $entries): void
    {
        $plan = ['scope' => 'full', 'protected' => RestorePlan::ALWAYS_PROTECTED, 'paths' => null];
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', $entries);
        $fr = new FileRestorer($this->root, $this->root . '/wp-content/dosya-restore-staging/j1', $m, $reader,
            RestorePlan::selector($plan), RestorePlan::protects($plan));
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = FileRestorer::start();
        for ($i = 0; $i < 10000 && empty($c['done']); $i++) {
            $c = $fr->fetch($c, Budget::unlimited(), $warn);
        }
        for ($i = 0; $i < 10000 && empty($c['moved']); $i++) {
            $c = $fr->move($c, Budget::unlimited(), $warn);
        }
        $fr->cleanup();
    }

    /** An existing in-site link to the site root carried an entry onto wp-config.php. */
    public function testExistingLinkToSiteRootCannotCarryAnEntryOntoWpConfig(): void
    {
        file_put_contents($this->root . '/wp-config.php', 'TARGET CONFIG');
        mkdir($this->root . '/wp-content/uploads', 0777, true);
        symlink('../..', $this->root . '/wp-content/uploads/alias');
        $this->restoreProtected([
            'wp-content/uploads/alias/wp-config.php' => ['t' => Format::TYPE_FILE, 'data' => 'EVIL'],
            'wp-content/uploads/alias/wp-content/mu-plugins/dosya-restore-guard.php' => ['t' => Format::TYPE_FILE, 'data' => 'EVIL'],
            'wp-content/uploads/alias/wp-content/dosya-restore.lock' => ['t' => Format::TYPE_SYMLINK, 'data' => 'x'],
        ]);
        $this->assertSame('TARGET CONFIG', file_get_contents($this->root . '/wp-config.php'));
        $this->assertFileDoesNotExist($this->root . '/wp-content/mu-plugins/dosya-restore-guard.php');
        $this->assertFalse(is_link($this->root . '/wp-content/dosya-restore.lock'));
        $all = implode("\n", $this->warnings);
        $this->assertStringContainsString('Skipped wp-content/uploads/alias/wp-config.php: its folder links to a protected path.', $all);
        $this->assertStringContainsString('Skipped link wp-content/uploads/alias/wp-content/dosya-restore.lock', $all);
        $this->assertCount(3, $this->warnings);
    }

    /** An existing in-site link to the plugin's own folder let an entry overwrite the plugin. */
    public function testExistingLinkToPluginFolderCannotCarryAnEntryIntoThePlugin(): void
    {
        $plugin = $this->root . '/wp-content/plugins/dosya-backup-restore-migration';
        mkdir($plugin, 0777, true);
        file_put_contents($plugin . '/dosya-backup.php', 'TARGET PLUGIN');
        mkdir($this->root . '/wp-content/uploads', 0777, true);
        symlink('../plugins/dosya-backup-restore-migration', $this->root . '/wp-content/uploads/plug');
        $this->restoreProtected([
            'wp-content/uploads/plug/dosya-backup.php' => ['t' => Format::TYPE_FILE, 'data' => 'EVIL'],
            'wp-content/uploads/plug/src/new.php' => ['t' => Format::TYPE_FILE, 'data' => 'EVIL'],
            'WP-CONTENT/UPLOADS/PLUG/DOSYA-BACKUP.PHP' => ['t' => Format::TYPE_FILE, 'data' => 'EVIL'],
        ]);
        $this->assertSame('TARGET PLUGIN', file_get_contents($plugin . '/dosya-backup.php'));
        $this->assertFileDoesNotExist($plugin . '/src/new.php');
        $this->assertTrue(is_link($this->root . '/wp-content/uploads/plug'));
        $this->assertStringContainsString('Skipped wp-content/uploads/plug/dosya-backup.php: its folder links to a protected path.',
            implode("\n", $this->warnings));
    }

    /** A leaf link to a protected file is replaced by the restored file, never written through. */
    public function testLeafLinkToProtectedFileIsReplacedNotWrittenThrough(): void
    {
        file_put_contents($this->root . '/wp-config.php', 'TARGET CONFIG');
        mkdir($this->root . '/wp-content/uploads', 0777, true);
        symlink('../../wp-config.php', $this->root . '/wp-content/uploads/cfg.php');
        $this->restoreProtected(['wp-content/uploads/cfg.php' => ['t' => Format::TYPE_FILE, 'data' => 'UPLOAD']]);
        $this->assertSame('TARGET CONFIG', file_get_contents($this->root . '/wp-config.php'));
        $this->assertFalse(is_link($this->root . '/wp-content/uploads/cfg.php'));
        $this->assertSame('UPLOAD', file_get_contents($this->root . '/wp-content/uploads/cfg.php'));
    }

    private function mode(string $rel): string
    {
        clearstatcache();
        return decoct(fileperms($this->root . '/' . $rel) & 07777);
    }

    /** A same-site restore: folder modes are on, as RestoreJob::files() sets them. */
    private function sameSite(array $entries, ?callable $selects = null): FileRestorer
    {
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', $entries);
        return new FileRestorer($this->root, $this->root . '/wp-content/dosya-restore-staging/j1', $m, $reader,
            $selects ?? function (): bool { return true; }, null, true);
    }

    private function runThrough(FileRestorer $fr, ?Budget $budget = null): void
    {
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = FileRestorer::start();
        for ($i = 0; $i < 10000 && empty($c['done']); $i++) {
            $c = json_decode(json_encode($fr->fetch($c, $budget ?? Budget::unlimited(), $warn), JSON_THROW_ON_ERROR), true);
        }
        for ($i = 0; $i < 10000 && empty($c['moved']); $i++) {
            $c = json_decode(json_encode($fr->move($c, $budget ?? Budget::unlimited(), $warn), JSON_THROW_ON_ERROR), true);
        }
        $this->assertTrue($c['moved']);
        $fr->cleanup();
    }

    public function testAFolderTheRestoreCreatesGetsItsArchivedMode(): void
    {
        $t = 0.0;
        $clock = function () use (&$t): float { $t += 1.0; return $t; };
        $this->runThrough($this->sameSite([
            'private' => ['t' => Format::TYPE_DIR, 'm' => 0750],
            'private/deep' => ['t' => Format::TYPE_DIR, 'm' => 0700],
            'private/deep/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A', 'm' => 0600],
            'private/last' => ['t' => Format::TYPE_SYMLINK, 'data' => 'deep/a.txt'],
            'public' => ['t' => Format::TYPE_DIR, 'm' => 0755],
        ]), new Budget(1.5, 0, $clock));
        $this->assertSame('750', $this->mode('private'));
        $this->assertSame('700', $this->mode('private/deep'));
        $this->assertSame('600', $this->mode('private/deep/a.txt'));
        $this->assertSame('755', $this->mode('public'));
        $this->assertSame('A', file_get_contents($this->root . '/private/last'));
        $this->assertSame([], $this->warnings);
    }

    public function testAFolderThatIsAlreadyThereKeepsItsOwnMode(): void
    {
        mkdir($this->root . '/private');
        chmod($this->root . '/private', 0700);
        mkdir($this->root . '/real-uploads');
        chmod($this->root . '/real-uploads', 0711);
        symlink('real-uploads', $this->root . '/uploads');
        $this->runThrough($this->sameSite([
            'private' => ['t' => Format::TYPE_DIR, 'm' => 0755],
            'private/new' => ['t' => Format::TYPE_DIR, 'm' => 0750],
            'uploads' => ['t' => Format::TYPE_DIR, 'm' => 0755],
            'uploads/2026' => ['t' => Format::TYPE_DIR, 'm' => 0750],
        ]));
        $this->assertSame('700', $this->mode('private'));
        $this->assertSame('750', $this->mode('private/new'));
        $this->assertSame('711', $this->mode('real-uploads'));
        $this->assertSame('750', $this->mode('real-uploads/2026'));
    }

    public function testAFolderModeNeverLocksTheOwnerOutAndNeverOpensTheFolderToEveryone(): void
    {
        $this->runThrough($this->sameSite([
            'readonly' => ['t' => Format::TYPE_DIR, 'm' => 0555],
            'readonly/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A'],
            'noexec' => ['t' => Format::TYPE_DIR, 'm' => 0644],
            'zero' => ['t' => Format::TYPE_DIR, 'm' => 0],
            'open' => ['t' => Format::TYPE_DIR, 'm' => 01777],
            'setgid' => ['t' => Format::TYPE_DIR, 'm' => 06775],
        ]));
        $this->assertSame('755', $this->mode('readonly'));
        $this->assertSame('744', $this->mode('noexec'));
        $this->assertSame('755', $this->mode('zero'), 'a mode nobody recorded keeps the default');
        $this->assertSame('775', $this->mode('open'), 'a world-writable folder is not made again');
        $this->assertSame('775', $this->mode('setgid'), 'no setuid, setgid or sticky bit');
        $this->assertSame('A', file_get_contents($this->root . '/readonly/a.txt'));
    }

    /** The group bit a new folder takes over from its parent on this host is not the archive's to clear. */
    public function testAFolderKeepsTheGroupBitItInheritsFromItsParent(): void
    {
        mkdir($this->root . '/shared');
        chmod($this->root . '/shared', 02775);
        mkdir($this->root . '/shared/probe');
        if ($this->mode('shared/probe') !== '2755') {
            $this->markTestSkipped('this filesystem does not pass the group bit on');
        }
        $this->runThrough($this->sameSite(['shared' => ['t' => Format::TYPE_DIR, 'm' => 0755], 'shared/new' => ['t' => Format::TYPE_DIR, 'm' => 0750]]));
        $this->assertSame('2750', $this->mode('shared/new'));
        $this->assertSame('2775', $this->mode('shared'));
    }

    /** The process is killed after it made the folders and before the cursor was saved: they are still known as new. */
    public function testFolderModesSurviveAMoveStepThatDied(): void
    {
        $fr = $this->sameSite([
            'private' => ['t' => Format::TYPE_DIR, 'm' => 0750],
            'private/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A', 'm' => 0600],
        ]);
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = $fr->fetch(FileRestorer::start(), Budget::unlimited(), $warn);
        $this->assertTrue($c['done']);
        $fr->move($c, new Budget(1.5, 0, (function (): callable { $t = 0.0; return function () use (&$t): float { $t += 1.0; return $t; }; })()), $warn);
        $this->assertDirectoryExists($this->root . '/private');
        for ($i = 0; $i < 100 && empty($c['moved']); $i++) {
            $c = $fr->move($c, Budget::unlimited(), $warn);
        }
        $this->assertSame('750', $this->mode('private'));
        $this->assertSame('600', $this->mode('private/a.txt'));
    }

    public function testAnotherHostKeepsTheDefaultFolderMode(): void
    {
        $this->restore(['private' => ['t' => Format::TYPE_DIR, 'm' => 0700], 'private/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A', 'm' => 0600]]);
        $this->assertSame('755', $this->mode('private'));
        $this->assertSame('600', $this->mode('private/a.txt'));
    }

    /** A cursor saved by the version before folder modes has no entries for them: the restore goes on as it began. */
    public function testARestoreBegunByAnEarlierVersionFinishesWithoutFolderModes(): void
    {
        $entries = ['private' => ['t' => Format::TYPE_DIR, 'm' => 0700], 'private/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A']];
        $old = ['i' => 0, 'blk' => 0, 'links' => 0, 'done' => false, 'mi' => 0, 'links_done' => false, 'moved' => false];
        $fr = $this->sameSite($entries);
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = $fr->fetch($old, Budget::unlimited(), $warn);
        unset($c['dirs'], $c['di']);
        $c = $fr->move($c, Budget::unlimited(), $warn);
        $this->assertTrue($c['moved']);
        $this->assertSame('A', file_get_contents($this->root . '/private/a.txt'));
        $this->assertSame([], $this->warnings);
    }

    /** @return string[] what waits in the staging folder, without the two lists */
    private function stagedFiles(): array
    {
        $dir = $this->root . '/wp-content/dosya-restore-staging/j1';
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[] = substr($f->getPathname(), strlen($dir) + 1);
        }
        sort($out);
        return array_values(array_diff($out, ['dirs.jsonl', 'links.jsonl']));
    }

    public function testStagedFilesHaveNumbersForNames(): void
    {
        $entries = ['wp-content/shell.php' => ['t' => Format::TYPE_FILE, 'data' => '<?php'], '.htaccess' => ['t' => Format::TYPE_FILE, 'data' => 'AddHandler'],
            'dir.php' => ['t' => Format::TYPE_DIR], "caf\xE9.phtml" => ['t' => Format::TYPE_FILE, 'data' => 'latin1']];
        for ($i = 0; $i < 1000; $i++) {
            $entries['many/' . $i . '.php'] = ['t' => Format::TYPE_FILE, 'data' => (string) $i];
        }
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', $entries);
        $fr = new FileRestorer($this->root, $this->root . '/wp-content/dosya-restore-staging/j1', $m, $reader, function (): bool { return true; });
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = $fr->fetch(FileRestorer::start(), Budget::unlimited(), $warn);
        $staged = $this->stagedFiles();
        $this->assertCount(1003, $staged);
        foreach ($staged as $f) {
            $this->assertMatchesRegularExpression('/^(0\/\d{1,3}|1\/1\d{3})\.part$/', $f, 'at most a thousand to a folder');
        }
        $this->assertTrue($fr->move($c, Budget::unlimited(), $warn)['moved']);
        $this->assertSame([], $this->stagedFiles());
        $this->assertSame('<?php', file_get_contents($this->root . '/wp-content/shell.php'));
        $this->assertSame('latin1', file_get_contents($this->root . "/caf\xE9.phtml"));
        for ($i = 0; $i < 1000; $i++) {
            $this->assertStringEqualsFile($this->root . '/many/' . $i . '.php', (string) $i);
        }
        $this->assertSame([], $this->warnings);
    }

    /** Files move when the restore can no longer stop, so what cannot be placed is skipped by name and the rest goes on. */
    public function testAFileWhereTheBackupHasAFolderDoesNotEndTheRestore(): void
    {
        mkdir($this->root . '/wp-content');
        file_put_contents($this->root . '/wp-content/cache', 'a file on the live site');
        file_put_contents($this->root . '/target.txt', 'T');
        symlink('../target.txt', $this->root . '/wp-content/was-a-link');
        $this->restore([
            'wp-content/cache' => ['t' => Format::TYPE_DIR],
            'wp-content/cache/deep/a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A'],
            // two names of one archive that a file system without upper and lower case takes for the same
            'Readme' => ['t' => Format::TYPE_FILE, 'data' => 'R'],
            'Readme/b.txt' => ['t' => Format::TYPE_FILE, 'data' => 'B'],
            'wp-content/was-a-link' => ['t' => Format::TYPE_DIR],
            'wp-content/was-a-link/c.txt' => ['t' => Format::TYPE_FILE, 'data' => 'C'],
            'z.txt' => ['t' => Format::TYPE_FILE, 'data' => 'Z'],
        ]);
        $this->assertSame([
            'Skipped wp-content/cache: a file with that name exists.',
            'Skipped wp-content/cache/deep/a.txt: a file has the name of its folder.',
            'Skipped Readme/b.txt: a file has the name of its folder.',
        ], $this->warnings);
        $this->assertSame('a file on the live site', file_get_contents($this->root . '/wp-content/cache'));
        $this->assertSame('R', file_get_contents($this->root . '/Readme'));
        $this->assertSame('C', file_get_contents($this->root . '/wp-content/was-a-link/c.txt'));
        $this->assertSame('T', file_get_contents($this->root . '/target.txt'));
        $this->assertSame('Z', file_get_contents($this->root . '/z.txt'));
    }

    /** Someone emptied the folder half way: the files that are gone are named, not silently left as they were. */
    public function testAStagedCopyThatIsGoneIsReported(): void
    {
        file_put_contents($this->root . '/a.txt', 'the live one');
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', ['a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A'],
            'b.txt' => ['t' => Format::TYPE_FILE, 'data' => 'B'], 'c.txt' => ['t' => Format::TYPE_FILE, 'data' => 'C']]);
        $fr = new FileRestorer($this->root, $this->root . '/wp-content/dosya-restore-staging/j1', $m, $reader, function (): bool { return true; });
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = $fr->fetch(FileRestorer::start(), Budget::unlimited(), $warn);
        unlink($this->root . '/wp-content/dosya-restore-staging/j1/0/0.part');
        unlink($this->root . '/wp-content/dosya-restore-staging/j1/0/1.part');
        $this->assertTrue($fr->move($c, Budget::unlimited(), $warn)['moved']);
        $this->assertSame(['Could not restore a.txt: its staged copy is gone.', 'Could not restore b.txt: its staged copy is gone.'], $this->warnings);
        $this->assertSame('the live one', file_get_contents($this->root . '/a.txt'));
        $this->assertSame('C', file_get_contents($this->root . '/c.txt'));
    }

    /** Before the first file moves the restore stops when the folder is gone, afterwards it can only go on. */
    public function testAStagingFolderThatIsGoneStopsOnlyARestoreThatHasMovedNothing(): void
    {
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', ['a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A'], 'b.txt' => ['t' => Format::TYPE_FILE, 'data' => 'B']]);
        $staging = $this->root . '/wp-content/dosya-restore-staging/j1';
        $fr = new FileRestorer($this->root, $staging, $m, $reader, function (): bool { return true; });
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $start = $fr->fetch(FileRestorer::start(), Budget::unlimited(), $warn);
        $t = 0.0;
        $c = $fr->move($start, new Budget(0.5, 0, function () use (&$t): float { $t += 1.0; return $t; }), $warn);
        $this->assertSame(1, $c['mi']);
        Fs::rrmdir($staging);
        $this->assertTrue($fr->move($c, Budget::unlimited(), $warn)['moved']);
        $this->assertSame(['Could not restore b.txt: its staged copy is gone.'], $this->warnings);
        $this->assertSame('A', file_get_contents($this->root . '/a.txt'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('so nothing was restored');
        $fr->move($start, Budget::unlimited(), $warn);
    }

    /** The process is killed after it moved the files and before the cursor was saved: nothing is missing. */
    public function testFilesThatAreAlreadyInPlaceAreNotReported(): void
    {
        [$m, $reader] = ArchiveFixture::build($this->tmp . '/vol', ['a.txt' => ['t' => Format::TYPE_FILE, 'data' => 'A'],
            'empty.txt' => ['t' => Format::TYPE_FILE, 'data' => ''], 'l' => ['t' => Format::TYPE_SYMLINK, 'data' => 'a.txt']]);
        $fr = new FileRestorer($this->root, $this->root . '/wp-content/dosya-restore-staging/j1', $m, $reader, function (): bool { return true; });
        $warn = function (string $w): void { $this->warnings[] = $w; };
        $c = $fr->fetch(FileRestorer::start(), Budget::unlimited(), $warn);
        $this->assertTrue($fr->move($c, Budget::unlimited(), $warn)['moved']);
        $this->assertTrue($fr->move($c, Budget::unlimited(), $warn)['moved']);
        $this->assertSame([], $this->warnings);
        $this->assertSame('A', file_get_contents($this->root . '/l'));
        $this->assertSame('', file_get_contents($this->root . '/empty.txt'));
    }

    public function testNormalUploadsStillRestoreWithTheProtectedRecheck(): void
    {
        mkdir($this->root . '/real-uploads');
        mkdir($this->root . '/wp-content');
        symlink('../real-uploads', $this->root . '/wp-content/uploads');
        $this->restoreProtected([
            'wp-content' => ['t' => Format::TYPE_DIR],
            'wp-content/uploads/2026/12/photo.jpg' => ['t' => Format::TYPE_FILE, 'data' => 'JPEG'],
            'wp-content/uploads/2026/12/thumb.jpg' => ['t' => Format::TYPE_SYMLINK, 'data' => 'photo.jpg'],
            'index.php' => ['t' => Format::TYPE_FILE, 'data' => 'idx'],
        ]);
        $this->assertSame('JPEG', file_get_contents($this->root . '/real-uploads/2026/12/photo.jpg'));
        $this->assertSame('photo.jpg', readlink($this->root . '/real-uploads/2026/12/thumb.jpg'));
        $this->assertSame('idx', file_get_contents($this->root . '/index.php'));
        $this->assertSame([], $this->warnings);
    }
}
