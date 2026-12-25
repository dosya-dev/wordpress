<?php
namespace Dosya\Backup\Tests\integration\Db;

use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\MysqliConnection;
use Dosya\Backup\Db\MysqliDb;
use Dosya\Backup\Db\UrlPairs;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\integration\DbTestCase;
use Dosya\Backup\Tests\integration\Support\Fixture;

final class DbImporterTest extends DbTestCase
{
    private string $dir;
    private string $target;
    private MysqliDb $tdb;
    /** @var string[] what finishSwap() said */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/imp-' . bin2hex(random_bytes(4));
        $this->target = 'u' . bin2hex(random_bytes(3)) . '_';
        $this->tdb = $this->connect($this->target);
        $o = $this->db->ident($this->prefix . 'options');
        $this->db->exec("CREATE TABLE $o (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL)");
        $rows = [
            ['siteurl', 'http://a.test'],
            ['home', 'http://a.test'],
            [$this->prefix . 'user_roles', serialize(['administrator' => ['name' => 'Administrator']])],
            [$this->prefix . 'rocket_settings', 'keep-me'],
            ['widget', serialize(['url' => 'http://a.test/page', 'n' => 3])],
        ];
        foreach ($rows as [$n, $v]) {
            $this->db->exec("INSERT INTO $o (option_name, option_value) VALUES (" . $this->db->quote($n) . ', ' . $this->db->quote($v) . ')');
        }
        $um = $this->db->ident($this->prefix . 'usermeta');
        $this->db->exec("CREATE TABLE $um (umeta_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT, meta_key VARCHAR(255), meta_value LONGTEXT)");
        foreach ([$this->prefix . 'capabilities', $this->prefix . 'user_level', $this->prefix . 'rocket_meta', 'nickname'] as $k) {
            $this->db->exec("INSERT INTO $um (user_id, meta_key, meta_value) VALUES (1, " . $this->db->quote($k) . ", 'v')");
        }
        $log = $this->db->ident($this->prefix . 'log');
        $this->db->exec("CREATE TABLE $log (msg VARCHAR(20))");
        for ($i = 0; $i < 7; $i++) { $this->db->exec("INSERT INTO $log VALUES ('m$i')"); }
    }

    protected function tearDown(): void
    {
        foreach ($this->tdb->rows('SHOW TABLES') as $r) {
            $n = array_values($r)[0];
            if (strpos($n, $this->target) === 0) { $this->tdb->exec('DROP TABLE ' . $this->tdb->ident($n)); }
        }
        Fs::rrmdir($this->dir);
        parent::tearDown();
    }

    private function runAll(DbImporter $imp, array $c, array $pairs): array
    {
        do { $c = $imp->import($c, Budget::unlimited()); } while (empty($c['done']));
        do { $c = $imp->transform($c, $pairs, Budget::unlimited(), function (): void {}); } while ($c['tr']['stage'] !== 'done');
        $c = $imp->swap($c);
        $imp->finishSwap($c, function (string $w): void { $this->warnings[] = $w; });
        return $c;
    }

    /** A connection that refuses the name of every check, as MySQL 8 does while a live table has it. */
    private function mysql8(): MysqliConnection
    {
        $conn = new \mysqli((string) getenv('DOSYA_TEST_DB_HOST'), (string) getenv('DOSYA_TEST_DB_USER'), (string) getenv('DOSYA_TEST_DB_PASS'), (string) getenv('DOSYA_TEST_DB_NAME'));
        $conn->set_charset('utf8mb4');
        return new class($conn, $this->prefix) extends MysqliConnection {
            public function exec(string $sql): int
            {
                if (preg_match('/^CREATE TABLE .*CONSTRAINT (`[^`]+`) CHECK/s', $sql, $m) === 1) {
                    throw new DbException('Duplicate check constraint name ' . $m[1]);
                }
                return parent::exec($sql);
            }
        };
    }

    /** MySQL 8 wants the name of a check to be unique in the whole database, and the live table still holds it while the restored one is made. */
    public function testATableWithNamedChecksRestoresOntoItself(): void
    {
        $t = $this->db->ident($this->prefix . 'stock');
        $this->db->exec("CREATE TABLE $t (id INT NOT NULL PRIMARY KEY, n INT, m INT, CONSTRAINT " . $this->db->ident($this->prefix . 'stock_n') . ' CHECK (n >= 0), CONSTRAINT other CHECK (m < 10))');
        if (strpos((string) array_values($this->db->rows("SHOW CREATE TABLE $t")[0])[1], 'CHECK') === false) {
            $this->markTestSkipped('This server reads a check and forgets it.');
        }
        $this->db->exec("INSERT INTO $t VALUES (1, 5, 5)");
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $imp = new DbImporter($this->mysql8(), $reader);
        $imp->dropOld($this->runAll($imp, $imp->plan($m, [$this->prefix . 'stock'], $this->prefix, $this->prefix), []));
        $this->assertSame([['id' => '1', 'n' => '5', 'm' => '5']], $this->db->rows("SELECT * FROM $t"));
        foreach (['(2, -1, 1)', '(2, 1, 11)'] as $row) {
            try {
                $this->db->exec("INSERT INTO $t VALUES $row");
                $this->fail('the restored table lost a check');
            } catch (DbException $e) {
                $this->assertStringContainsStringIgnoringCase('constraint', $e->getMessage());
            }
        }
    }

    /** A plugin that looks for one of its checks later does not find it: who runs the restore learns that now, once for each table. @dataProvider prefixes */
    public function testATableWhoseChecksGotNewNamesIsNamedInAWarning(bool $copy): void
    {
        $name = $this->prefix . 'stock_n';
        foreach (['stock' => 'n INT, m INT, CONSTRAINT ' . $this->db->ident($name) . ' CHECK (n >= 0), CONSTRAINT other CHECK (m < 10)',
            'price' => 'n INT, m INT, CHECK (m > 0), CONSTRAINT Price_Ok CHECK (n > 0)', 'plain' => 'n INT, CHECK (n > 0)'] as $t => $body) {
            $this->db->exec('CREATE TABLE ' . $this->db->ident($this->prefix . $t) . " (id INT NOT NULL PRIMARY KEY, $body)");
        }
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        if (strpos($reader->readAll($m->tables[$this->prefix . 'plain']['schema']), 'CHECK') === false) {
            $this->markTestSkipped('This server reads a check and forgets it.');
        }
        $imp = new DbImporter($this->mysql8(), $reader);
        $to = $copy ? $this->target : $this->prefix;
        $imp->dropOld($this->runAll($imp, $imp->plan($m, null, $this->prefix, $to), []));

        $about = function (string $table) use ($to): array {
            return array_values(array_filter($this->warnings, function (string $w) use ($to, $table): bool { return strpos($w, 'table ' . $to . $table . ' ') !== false; }));
        };
        $this->assertCount(2, $this->warnings, implode("\n", $this->warnings));
        $names = function (string $table) use ($about): array {
            preg_match_all('/"(\w+)"/', $about($table)[0] ?? '', $m);
            sort($m[1]);
            return $m[1];
        };
        $this->assertSame(['other', $name], $names('stock'));
        $this->assertSame(['Price_Ok'], $names('price'), 'a check nobody named has the name the server gives it again');
        $this->assertStringContainsString('no data is missing', $about('price')[0]);
    }

    public function prefixes(): array { return ['onto itself' => [false], 'as a copy next to it' => [true]]; }

    public function testMigratesIntoANewPrefixAndUrl(): void
    {
        $other = $this->tdb->ident($this->target . 'other');
        $this->tdb->exec("CREATE TABLE $other (id INT)");
        $live = $this->tdb->ident($this->target . 'options');
        $this->tdb->exec("CREATE TABLE $live (option_id INT PRIMARY KEY, option_name VARCHAR(191), option_value TEXT)");
        $this->tdb->exec("INSERT INTO $live VALUES (1, 'siteurl', 'http://old-target.test')");

        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $imp = new DbImporter($this->tdb, $reader);
        $c = $this->runAll($imp, $imp->plan($m, null, $this->prefix, $this->target), UrlPairs::build('http://a.test', 'https://b.test'));

        $this->assertSame('https://b.test', $this->tdb->value("SELECT option_value FROM $live WHERE option_name = 'siteurl'"));
        $widget = unserialize((string) $this->tdb->value("SELECT option_value FROM $live WHERE option_name = 'widget'"));
        $this->assertSame(['url' => 'https://b.test/page', 'n' => 3], $widget);
        $this->assertSame('0', (string) $this->tdb->value("SELECT COUNT(*) FROM $other"));
        $this->assertSame([DbImporter::oldName($this->target . 'options')], $c['swapped']);
        $imp->dropOld($c);
        $this->assertNull($this->tdb->value("SHOW TABLES LIKE '" . DbImporter::oldName($this->target . 'options') . "'"));
    }

    public function testPrefixChangeRenamesOnlyCoreKeys(): void
    {
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $imp = new DbImporter($this->tdb, $reader);
        $this->runAll($imp, $imp->plan($m, null, $this->prefix, $this->target), []);
        $names = array_column($this->tdb->rows('SELECT option_name FROM ' . $this->tdb->ident($this->target . 'options')), 'option_name');
        $this->assertContains($this->target . 'user_roles', $names);
        $this->assertContains($this->prefix . 'rocket_settings', $names);
        $this->assertNotContains($this->prefix . 'user_roles', $names);
        $keys = array_column($this->tdb->rows('SELECT meta_key FROM ' . $this->tdb->ident($this->target . 'usermeta') . ' ORDER BY umeta_id'), 'meta_key');
        $this->assertSame([$this->target . 'capabilities', $this->target . 'user_level', $this->prefix . 'rocket_meta', 'nickname'], $keys);
    }

    /**
     * An archive that carries the plugin's
     * jobs table must not replace the live one, or a queued restore with a
     * plan of the archive's own would run next.
     */
    public function testArchiveJobsTableNeverReplacesTheLiveOne(): void
    {
        $src = $this->db->ident($this->prefix . 'dosya_jobs');
        $this->db->exec("CREATE TABLE $src (id INT PRIMARY KEY, state VARCHAR(20))");
        $this->db->exec("INSERT INTO $src VALUES (1, 'planted')");
        $live = $this->tdb->ident($this->target . 'dosya_jobs');
        $this->tdb->exec("CREATE TABLE $live (id INT PRIMARY KEY, state VARCHAR(20))");
        $this->tdb->exec("INSERT INTO $live VALUES (7, 'running')");

        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $this->assertArrayHasKey($this->prefix . 'dosya_jobs', $m->tables);
        $imp = new DbImporter($this->tdb, $reader);
        $plan = $imp->plan($m, null, $this->prefix, $this->target);
        $this->assertNotContains($this->target . 'dosya_jobs', array_column($plan['tables'], 'new'));
        $this->assertContains($this->target . 'options', array_column($plan['tables'], 'new'));
        $this->runAll($imp, $plan, []);

        $this->assertSame([['id' => '7', 'state' => 'running']], array_map(function (array $r): array { return array_map('strval', $r); }, $this->tdb->rows("SELECT id, state FROM $live")));
        $this->db->exec("DROP TABLE $src");
    }

    public function testFailedImportLeavesLiveTablesUntouched(): void
    {
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $live = $this->tdb->ident($this->target . 'options');
        $this->tdb->exec("CREATE TABLE $live (option_id INT PRIMARY KEY, option_name VARCHAR(191), option_value TEXT)");
        $this->tdb->exec("INSERT INTO $live VALUES (1, 'siteurl', 'http://live.test')");
        $vol = $this->dir . '/v0001.dosya';
        $bytes = file_get_contents($vol);
        $bytes[200] = chr(ord($bytes[200]) ^ 0xFF);
        file_put_contents($vol, $bytes);

        $imp = new DbImporter($this->tdb, $reader);
        try {
            $this->runAll($imp, $imp->plan($m, null, $this->prefix, $this->target), []);
            $this->fail('expected a checksum failure');
        } catch (\UnexpectedValueException $e) {
            $imp->dropShadows($imp->plan($m, null, $this->prefix, $this->target));
        }
        $this->assertSame('http://live.test', $this->tdb->value("SELECT option_value FROM $live WHERE option_id = 1"));
    }

    /**
     * Two installs share the database; an archive restored on ours names the
     * other's table. The plan is refused before a shadow is created, and the other install keeps its table.
     */
    public function testArchiveNamingAnotherInstallsTableIsRefusedBeforeAnythingRuns(): void
    {
        $foreign = 'z' . bin2hex(random_bytes(3)) . '_posts';
        $fq = $this->tdb->ident($foreign);
        $this->tdb->exec("CREATE TABLE $fq (id INT PRIMARY KEY, title VARCHAR(20))");
        $this->tdb->exec("INSERT INTO $fq VALUES (1, 'theirs')");
        try {
            [$m, $reader] = Fixture::dump($this->db, $this->dir);
            // the archive keeps our log table's real schema and rows but files them under the other install's name
            $m->tables[$foreign] = $m->tables[$this->prefix . 'log'];
            unset($m->tables[$this->prefix . 'log']);
            $imp = new DbImporter($this->tdb, $reader);
            try {
                $imp->plan($m, null, $this->prefix, $this->target);
                $this->fail('expected the plan to be refused');
            } catch (DbException $e) {
                $this->assertStringContainsString('"' . $foreign . '"', $e->getMessage());
                $this->assertStringContainsString('table prefix "' . $this->target . '"', $e->getMessage());
            }
            $this->assertSame('theirs', $this->tdb->value("SELECT title FROM $fq WHERE id = 1"));
            $this->assertNull($this->tdb->value("SHOW TABLES LIKE '" . DbImporter::shadowName($foreign) . "'"));
            $this->assertNull($this->tdb->value("SHOW TABLES LIKE '" . DbImporter::shadowName($this->target . 'options') . "'"));
        } finally {
            $this->tdb->exec("DROP TABLE IF EXISTS $fq");
        }
    }

    /** A view file whose CREATE VIEW names something other than the manifest's view is skipped with a warning, not run. */
    public function testViewDefinitionNamingAnotherViewIsNotRestored(): void
    {
        $this->db->exec('CREATE VIEW ' . $this->db->ident($this->prefix . 'v') . ' AS SELECT msg FROM ' . $this->db->ident($this->prefix . 'log'));
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $this->assertArrayHasKey($this->prefix . 'v', $m->views);
        $m->views[$this->prefix . 'v2'] = $m->views[$this->prefix . 'v'];
        unset($m->views[$this->prefix . 'v']);
        $warnings = [];
        $imp = new DbImporter($this->tdb, $reader);
        $c = $imp->plan($m, null, $this->prefix, $this->target);
        do { $c = $imp->import($c, Budget::unlimited()); } while (empty($c['done']));
        do { $c = $imp->transform($c, [], Budget::unlimited(), function (): void {}); } while ($c['tr']['stage'] !== 'done');
        $imp->finishSwap($imp->swap($c), function (string $w) use (&$warnings): void { $warnings[] = $w; });
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('names "' . $this->target . 'v" instead', $warnings[0]);
        $views = array_map(function (array $r): string { return (string) array_values($r)[0]; }, $this->tdb->rows("SHOW FULL TABLES WHERE Table_type = 'VIEW'"));
        $this->assertNotContains($this->target . 'v', $views);
        $this->assertNotContains($this->target . 'v2', $views);
    }

    public function testResumeAfterPartialPartOnTableWithoutUniqueKey(): void
    {
        // a budget that is spent after its first checks makes the dumper close a part after every batch: parts of 3, 3, 1 rows
        $d = 0.0;
        $dumpClock = function () use (&$d): float { $d += 1.0; return $d; };
        [$m, $reader] = Fixture::dump($this->db, $this->dir, 3, new Budget(1.5, 0, $dumpClock));
        $this->assertCount(3, $m->tables[$this->prefix . 'log']['parts']);
        $imp = new DbImporter($this->tdb, $reader);
        $c = $imp->plan($m, [$this->prefix . 'log'], $this->prefix, $this->target);
        $t = 0.0;
        $clock = function () use (&$t): float { $t += 1.0; return $t; };
        $c = $imp->import($c, new Budget(2.5, 0, $clock));
        $this->assertEmpty($c['done']);
        $shadow = $this->tdb->ident(DbImporter::shadowName($this->target . 'log'));
        $this->tdb->exec("INSERT INTO $shadow VALUES ('junk-from-crash')");
        do { $c = $imp->import($c, Budget::unlimited()); } while (empty($c['done']));
        $this->assertSame('7', (string) $this->tdb->value("SELECT COUNT(*) FROM $shadow"));
        $this->assertSame('0', (string) $this->tdb->value("SELECT COUNT(*) FROM $shadow WHERE msg = 'junk-from-crash'"));
    }

    public function testSetsTheConnectionCharsetFromTheManifest(): void
    {
        $tdb = $this->connect($this->target, 'latin1');
        $this->assertSame('latin1', $tdb->value('SELECT @@session.character_set_connection'));
        $log = $this->db->ident($this->prefix . 'log');
        $this->db->exec("ALTER TABLE $log CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->db->exec("INSERT INTO $log VALUES ('caf\u{e9} \u{1F600}')");
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $m->meta['site']['charset'] = 'utf8mb4';
        $imp = new DbImporter($tdb, $reader);
        $c = $imp->plan($m, [$this->prefix . 'log'], $this->prefix, $this->target);
        $this->assertSame('utf8mb4', $c['charset']);
        do { $c = $imp->import($c, Budget::unlimited()); } while (empty($c['done']));
        // the import ran on utf8mb4 (a 4-byte character survives) and the caller's latin1 is back afterwards
        $this->assertSame("caf\u{e9} \u{1F600}", $this->tdb->value('SELECT msg FROM ' . $this->tdb->ident($c['tables'][0]['shadow']) . " WHERE msg LIKE 'caf%'"));
        $this->assertSame('latin1', $tdb->value('SELECT @@session.character_set_connection'));
        $this->assertSame('latin1', $tdb->charset());
        $imp->dropShadows($c);
    }

    public function testUnsupportedDumpCharsetIsRejected(): void
    {
        [$m, $reader] = Fixture::dump($this->db, $this->dir);
        $m->meta['site']['charset'] = 'gbk';
        $imp = new DbImporter($this->tdb, $reader);
        $c = $imp->plan($m, [$this->prefix . 'log'], $this->prefix, $this->target);
        $this->expectException(\Dosya\Backup\Db\DbException::class);
        $imp->import($c, Budget::unlimited());
    }
}
