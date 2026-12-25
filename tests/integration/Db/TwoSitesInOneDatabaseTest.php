<?php
namespace Dosya\Backup\Tests\integration\Db;

use Dosya\Backup\Archive\BackupReader;
use Dosya\Backup\Archive\FileSink;
use Dosya\Backup\Archive\Format;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Archive\VolumeWriter;
use Dosya\Backup\Db\DbDumper;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\ForeignKeys;
use Dosya\Backup\Db\MysqliDb;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\integration\DbTestCase;
use Dosya\Backup\Tests\integration\Support\Fixture;

/**
 * Two sites share the database, told apart only by their prefix. A restore of ours may not tie itself to a table of
 * theirs through a foreign key, a view or a sequence, and our own foreign keys must work after the tables were swapped.
 */
final class TwoSitesInOneDatabaseTest extends DbTestCase
{
    private string $dir;
    private string $dumped;
    private string $theirs;
    private string $target;
    /** @var string[] */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/two-' . bin2hex(random_bytes(4));
        $this->theirs = 'n' . bin2hex(random_bytes(3)) . '_';
        $this->target = 'u' . bin2hex(random_bytes(3)) . '_';
        $this->table('posts', 'ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(50)');
        $this->db->exec('INSERT INTO ' . $this->own('posts') . " VALUES (1, 'ours 1'), (2, 'ours 2')");
        $this->table('posts', 'ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(50)', $this->theirs);
        $this->db->exec('INSERT INTO ' . $this->neighbour('posts') . " VALUES (1, 'theirs 1'), (2, 'theirs 2')");
    }

    protected function tearDown(): void
    {
        $rows = array_map('array_values', $this->db->rows('SHOW FULL TABLES'));
        usort($rows, function (array $a, array $b): int { return strcmp($b[1], $a[1]); });
        foreach ($rows as [$name, $type]) {
            foreach ([$this->theirs, $this->target] as $p) {
                if (strpos($name, $p) === 0) {
                    $this->db->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . $this->db->ident($name));
                }
            }
        }
        $this->db->exec('DROP FUNCTION IF EXISTS ' . $this->db->ident($this->theirs . 'fn'));
        $this->db->exec('DROP FUNCTION IF EXISTS ' . $this->db->ident($this->prefix . 'fn'));
        Fs::rrmdir($this->dir);
        parent::tearDown();
    }

    private function own(string $name): string { return $this->db->ident($this->prefix . $name); }
    private function neighbour(string $name): string { return $this->db->ident($this->theirs . $name); }
    private function restored(string $name): string { return $this->db->ident($this->target . $name); }

    private function table(string $name, string $body, ?string $prefix = null): void
    {
        $this->db->exec('CREATE TABLE ' . $this->db->ident(($prefix ?? $this->prefix) . $name) . " ($body) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** @return array{0:Manifest,1:BackupReader} */
    private function dump(): array
    {
        $this->dumped = $this->dir . '/' . bin2hex(random_bytes(3));
        return Fixture::dump($this->db, $this->dumped);
    }

    /** Puts another text for one view into the last dump. Whoever has the file of a backup can do that. */
    private function editView(array $dump, string $view, string $from, string $to): void
    {
        [$m, $reader] = $dump;
        $sql = str_replace($from, $to, $reader->readAll($m->views[$view]), $count);
        $this->assertGreaterThan(0, $count, $view);
        $m->views[$view] = $this->put($m, Format::TYPE_DB_SCHEMA, 'db/_views/' . $view . '.sql', $sql);
    }

    /** @return array where the new file is */
    private function put(Manifest $m, int $type, string $path, string $sql): array
    {
        $n = 90 + count(glob($this->dumped . '/v*.dosya'));
        $w = VolumeWriter::create(new FileSink(sprintf('%s/v%04d.dosya', $this->dumped, $n)), $m->meta['backup_id'], $n, time());
        $w->beginEntry($type, $path, 0644, time(), true);
        $w->write($sql);
        $at = ['b' => $m->meta['backup_id'], 'v' => $n, 'ho' => $w->endEntry()['ho']];
        $w->finish();
        return $at;
    }

    /** A dump with views whose selects somebody wrote by hand. @return array{0:Manifest,1:BackupReader} */
    private function dumpWith(array $selects): array
    {
        foreach (array_keys($selects) as $name) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS SELECT 'x' AS `x`");
        }
        $dump = $this->dump();
        foreach ($selects as $name => $select) {
            $this->editView($dump, $this->prefix . $name, "select 'x' AS `x`", $select);
        }
        return $dump;
    }

    private function printed(string $view): string
    {
        return (string) array_values($this->db->rows('SHOW CREATE VIEW ' . $view)[0])[1];
    }

    private function contents(string $view): array
    {
        $rows = $this->db->rows('SELECT * FROM ' . $view);
        sort($rows);
        return $rows;
    }

    private function onMariaDb(): bool
    {
        return stripos($this->db->serverVersion(), 'mariadb') !== false;
    }

    private function needsJsonTable(): void
    {
        try {
            $this->db->rows("SELECT j.c FROM JSON_TABLE('[1]', '$[*]' COLUMNS (c INT PATH '$')) j");
        } catch (DbException $e) {
            $this->markTestSkipped('This server has no JSON_TABLE.');
        }
    }

    /** MySQL 5.7 does not: a view cannot name its own queries there. */
    private function knowsWith(): bool
    {
        try {
            return $this->db->rows('WITH q AS (SELECT 1) SELECT * FROM q') !== [];
        } catch (DbException $e) {
            return false;
        }
    }

    /** Everything up to and including the swap. The old tables are still there: dropOld() runs later in the job. */
    private function swapped(DbImporter $imp, array $c): array
    {
        $warn = function (string $w): void { $this->warnings[] = $w; };
        do {
            $c = json_decode(json_encode($imp->import($c, Budget::unlimited()), JSON_THROW_ON_ERROR), true);
        } while (empty($c['done']));
        do {
            $c = json_decode(json_encode($imp->transform($c, [], Budget::unlimited(), $warn), JSON_THROW_ON_ERROR), true);
        } while ($c['tr']['stage'] !== 'done');
        $c = $imp->swap($c);
        $imp->finishSwap($c, $warn);
        return $c;
    }

    private function restoreTo(string $prefix, ?array $only = null, ?array $dump = null, ?MysqliDb $db = null): void
    {
        [$m, $reader] = $dump ?? $this->dump();
        $imp = new DbImporter($db ?? $this->db, $reader);
        $imp->dropOld($this->swapped($imp, $imp->plan($m, $only, $this->prefix, $prefix)));
    }

    /** Every foreign key of the tables under $prefix, as "table.columns > parent.columns rules", from the server. */
    private function keys(string $prefix): array
    {
        $out = [];
        foreach ($this->db->rows('SHOW FULL TABLES') as $r) {
            [$t, $type] = array_values($r);
            if ($type === 'BASE TABLE' && strpos($t, $prefix) === 0) {
                $ddl = (string) array_values($this->db->rows('SHOW CREATE TABLE ' . $this->db->ident($t))[0])[1];
                preg_match_all('/CONSTRAINT `([^`]+)` FOREIGN KEY \((.*?)\) REFERENCES (\S+) \((.*?)\)(.*?),?$/m', $ddl, $mm, PREG_SET_ORDER);
                foreach ($mm as [, $name, $cols, $parent, $pcols, $rules]) {
                    $out[$name] = sprintf('%s(%s) > %s(%s)%s', substr($t, strlen($prefix)), $cols, str_replace('`' . $prefix, '`', $parent), $pcols, $rules);
                }
            }
        }
        ksort($out);
        return $out;
    }

    private function views(string $prefix): array
    {
        $out = [];
        foreach ($this->db->rows("SHOW FULL TABLES WHERE Table_type = 'VIEW'") as $r) {
            $n = (string) array_values($r)[0];
            if (strpos($n, $prefix) === 0) {
                $out[] = substr($n, strlen($prefix));
            }
        }
        sort($out);
        return $out;
    }

    /** @return string[] warnings that name $what */
    private function about(string $what): array
    {
        return array_values(array_filter($this->warnings, function (string $w) use ($what): bool { return strpos($w, $what) !== false; }));
    }

    private function refused(string $sql): bool
    {
        $this->db->exec('SET SESSION foreign_key_checks = 1');
        try {
            $this->db->exec($sql);
            return false;
        } catch (DbException $e) {
            return true;
        } finally {
            $this->db->exec('SET SESSION foreign_key_checks = 0');
        }
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM ' . $table);
    }

    public function testAForeignKeyOnAnotherSitesTableIsLeftOutWithAWarning(): void
    {
        foreach (['notes' => 'ON DELETE CASCADE', 'locks' => 'ON DELETE RESTRICT', 'marks' => ''] as $name => $rule) {
            $this->table($name, 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NOT NULL, KEY post (post), CONSTRAINT '
                . $this->db->ident('fk_' . $name . '_theirs') . ' FOREIGN KEY (post) REFERENCES ' . $this->neighbour('posts') . " (ID) $rule, CONSTRAINT "
                . $this->db->ident('fk_' . $name . '_ours') . ' FOREIGN KEY (post) REFERENCES ' . $this->own('posts') . ' (ID)');
            $this->db->exec('INSERT INTO ' . $this->own($name) . ' VALUES (1, 1), (2, 2)');
        }
        $dump = $this->dump();
        // only the restored tables may still hold on to their posts
        foreach (['notes', 'locks', 'marks'] as $name) {
            $this->db->exec('DROP TABLE ' . $this->own($name));
        }
        $this->restoreTo($this->target, null, $dump);

        $this->assertSame(['fk_locks_ours', 'fk_marks_ours', 'fk_notes_ours'], array_keys($this->keys($this->target)));
        foreach (['notes', 'locks', 'marks'] as $name) {
            $w = $this->about('fk_' . $name . '_theirs');
            $this->assertCount(1, $w, implode("\n", $this->warnings));
            $this->assertStringContainsString($this->target . $name, $w[0]);
            $this->assertStringContainsString('"' . $this->theirs . 'posts"', $w[0]);
            $this->assertSame(2, $this->rowsIn($this->restored($name)));
        }
        $this->assertCount(3, $this->warnings, implode("\n", $this->warnings));
        $this->assertFalse($this->refused('DELETE FROM ' . $this->neighbour('posts') . ' WHERE ID = 1'), 'a restore of ours must not hold their rows');
        $this->assertSame(2, $this->rowsIn($this->restored('notes')), 'their delete must not reach our rows');
    }

    public function testAViewThatReadsAnotherSitesTableIsLeftOutWithAWarning(): void
    {
        $ours = $this->own('posts');
        $b = $this->neighbour('posts');
        $hostile = [
            'v_plain' => "SELECT ID, title FROM $b",
            'v_alias' => "SELECT x.ID FROM $b x",
            'v_join' => "SELECT o.ID FROM $ours o JOIN $b x ON x.ID = o.ID",
            'v_comma' => "SELECT o.ID FROM $ours o, $b x WHERE x.ID = o.ID",
            'v_nested' => "SELECT o.ID FROM $ours o LEFT JOIN ($ours p JOIN $b x ON x.ID = p.ID) ON p.ID = o.ID",
            'v_in' => "SELECT ID FROM $ours WHERE ID IN (SELECT ID FROM $b)",
            'v_select' => "SELECT ID, (SELECT MAX(title) FROM $b) m FROM $ours",
            'v_derived' => "SELECT d.ID FROM (SELECT ID FROM $b WHERE title <> 'x') d",
            'v_union' => "SELECT ID FROM $ours UNION ALL SELECT ID FROM $b",
            'v_order' => "SELECT ID FROM $ours ORDER BY (SELECT MAX(b.ID) FROM $b b)",
            'v_on' => "SELECT o.ID FROM $ours o JOIN $ours p ON p.ID = (SELECT MIN(b.ID) FROM $b b)",
            'v_cte' => "WITH q AS (SELECT ID FROM $b) SELECT q.ID FROM q",
            'v_schema' => 'SELECT TABLE_NAME FROM information_schema.TABLES',
        ];
        $honest = [
            'w_plain' => "SELECT ID, title AS `from` FROM $ours WHERE title <> ' from {$this->theirs}posts '",
            'w_join' => "SELECT o.ID, p.title, EXTRACT(YEAR FROM NOW()) y, TRIM(BOTH 'o' FROM p.title) t FROM $ours o LEFT JOIN $ours p ON p.ID = o.ID AND p.title <> 'x' ORDER BY o.ID LIMIT 5",
            'w_sub' => "SELECT d.c FROM (SELECT COUNT(*) c, title FROM $ours GROUP BY title HAVING COUNT(*) > 0) d WHERE EXISTS (SELECT 1 FROM $ours z WHERE z.title = d.title)",
            'w_union' => "SELECT ID FROM $ours UNION SELECT ID + 10 FROM $ours",
            'w_view' => 'SELECT ID FROM ' . $this->own('w_plain'),
            'w_cte' => "WITH q AS (SELECT ID FROM $ours), r (n) AS (SELECT ID FROM q) SELECT r.n FROM r JOIN q ON q.ID = r.n",
        ];
        if (!$this->knowsWith()) {
            unset($hostile['v_cte'], $honest['w_cte']);
        }
        foreach ($hostile + $honest as $name => $select) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS $select");
        }
        $this->restoreTo($this->target);

        $names = array_keys($honest);
        sort($names);
        $this->assertSame($names, $this->views($this->target), "every honest one and nothing else\n" . implode("\n", $this->warnings));
        foreach (array_keys($hostile) as $name) {
            $w = $this->about($this->target . $name . ':');
            $this->assertCount(1, $w, $name . "\n" . implode("\n", $this->warnings));
            $this->assertStringContainsString($name === 'v_schema' ? 'information_schema' : '"' . $this->theirs . 'posts"', $w[0]);
        }
        $this->assertCount(count($hostile), $this->warnings);
        if (isset($honest['w_cte'])) {
            $this->assertSame(2, $this->rowsIn($this->restored('w_cte')));
        }
        $this->assertSame(4, $this->rowsIn($this->restored('w_union')));
    }

    /** Rows a view makes itself, out of a text, a list of values or the numbers MariaDB generates, come from no table of anyone. */
    public function testAViewThatMakesItsOwnRowsComesBack(): void
    {
        $this->needsJsonTable();
        $ours = $this->own('posts');
        $row = $this->onMariaDb() ? '' : 'ROW';
        $views = [
            'w_json' => "SELECT p.ID, j.n, j.sku, j.qty FROM $ours p JOIN JSON_TABLE(CONCAT('[{\"sku\":\"', p.title, '\"},{\"sku\":\"b\",\"qty\":3}]'), '$[*]' COLUMNS (n FOR ORDINALITY,"
                . " sku VARCHAR(20) PATH '$.sku', qty INT PATH '$.qty' DEFAULT '7' ON EMPTY NULL ON ERROR, NESTED PATH '$.tags[*]' COLUMNS (tag INT PATH '$'))) AS j ON j.n > 0",
            'w_values' => "SELECT v.*, p.title FROM (VALUES $row(1, 'a'), $row(2, 'b')) v JOIN $ours p ON p.ID = 1",
            'w_lock' => "SELECT o.ID FROM $ours o JOIN $ours p ON p.ID = o.ID FOR UPDATE",
        ];
        if ($this->onMariaDb()) {
            $views['w_days'] = "SELECT s.seq, p.title FROM seq_1_to_4 s LEFT JOIN $ours p ON p.ID = s.seq";
            $views['w_steps'] = 'SELECT seq FROM seq_10_to_1_step_3';
        } else {
            $views['w_value'] = "SELECT JSON_VALUE('{\"a\":1.5}', '$.a' RETURNING DECIMAL(4,2) NULL ON EMPTY ERROR ON ERROR) v";
        }
        foreach ($views as $name => $select) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS $select");
        }
        $this->restoreTo($this->target);

        $this->assertSame([], $this->warnings);
        $rows = function (string $view): array { $r = $this->db->rows("SELECT * FROM $view"); sort($r); return $r; };
        foreach (array_keys($views) as $name) {
            $this->assertNotSame([], $rows($this->restored($name)), $name);
            $this->assertSame($rows($this->own($name)), $rows($this->restored($name)), $name);
        }
        // what they read on top of that is the copy's own table
        $this->db->exec('DELETE FROM ' . $this->restored('posts') . ' WHERE ID = 2');
        $this->assertSame(2, $this->rowsIn($this->restored('w_json')));
        $this->assertSame(4, $this->rowsIn($this->own('w_json')));
    }

    /** The other half: everything in there can hold a query, and the last look is needed for what the text alone does not show. */
    public function testAViewThatMakesItsRowsOutOfAnotherSitesTableIsLeftOut(): void
    {
        $this->needsJsonTable();
        $this->db->exec('CREATE FUNCTION ' . $this->neighbour('fn') . ' (x BIGINT) RETURNS BIGINT READS SQL DATA RETURN (SELECT MAX(ID) FROM ' . $this->neighbour('posts') . ')');
        $ours = $this->own('posts');
        $b = $this->neighbour('posts');
        $fn = $this->neighbour('fn');
        $row = $this->onMariaDb() ? '' : 'ROW';
        $json = function (string $text): string { return "JSON_TABLE($text, '$[*]' COLUMNS (c VARCHAR(50) PATH '$' NULL ON EMPTY)) j"; };
        $hostile = [
            'v_doc' => "SELECT j.c FROM $b x JOIN " . $json("CONCAT('[\"', x.title, '\"]')"),
            'v_after' => 'SELECT j.c, x.title FROM ' . $json("'[1]'") . " JOIN $b x",
            'v_on' => "SELECT j.c FROM $ours o LEFT JOIN " . $json("'[1]'") . " ON j.c = (SELECT MAX(title) FROM $b)",
            'v_values' => "SELECT v.* FROM (VALUES $row(1), $row((SELECT MAX(title) FROM $b))) v",
            'v_values_union' => "SELECT v.* FROM (VALUES $row(1) UNION SELECT title FROM $b) v",
            'v_values_on' => "SELECT v.*, x.title FROM (VALUES $row(1), $row(2)) v JOIN $b x",
            'v_lock' => "SELECT o.ID FROM (SELECT ID FROM $ours FOR UPDATE) o JOIN $b x ON x.ID = o.ID FOR UPDATE",
        ];
        $calls = [
            'v_fn' => 'SELECT j.c FROM ' . $json("CONCAT('[', $fn(1), ']')"),
            'v_fn_values' => "SELECT v.* FROM (VALUES $row(1), $row($fn(1))) v",
        ];
        if ($this->onMariaDb()) { // MySQL has no queries inside JSON_TABLE
            $hostile['v_query'] = 'SELECT j.c FROM ' . $json("(SELECT CONCAT('[\"', MAX(title), '\"]') FROM $b)");
            $hostile['v_seq'] = "SELECT s.seq, x.title FROM seq_1_to_2 s JOIN $b x ON x.ID = s.seq";
        }
        foreach ($hostile + $calls as $name => $select) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS $select");
        }
        $dump = $this->dump();
        foreach (array_keys($calls) as $name) {
            $this->editView($dump, $this->prefix . $name, $fn, $this->theirs . 'fn');
        }
        $this->restoreTo($this->target, null, $dump);

        $this->assertSame([], $this->views($this->target));
        foreach (array_keys($hostile + $calls) as $name) {
            $w = $this->about($this->target . $name . ':');
            $this->assertCount(1, $w, $name . "\n" . implode("\n", $this->warnings));
            $this->assertStringContainsString('"' . $this->theirs . (isset($calls[$name]) ? 'fn"' : 'posts"'), $w[0]);
        }
        $this->assertCount(count($hostile + $calls), $this->warnings);
    }

    /** MariaDB puts the name of the database in front of every table of a view with JSON_TABLE, and the backups of earlier versions hold it. */
    public function testAViewThatNamesItsOwnDatabaseComesBack(): void
    {
        $here = $this->db->ident((string) $this->db->value('SELECT DATABASE()')) . '.';
        $dumped = ['v_ours' => [$this->own('posts'), $here], 'v_theirs' => [$this->neighbour('posts'), $here], 'v_elsewhere' => [$this->own('posts'), '`mysql`.']];
        foreach ($dumped as $name => [$table]) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS SELECT p.ID FROM $table p");
        }
        $dump = $this->dump();
        foreach ($dumped as $name => [$table, $database]) {
            $this->editView($dump, $this->prefix . $name, $table, $database . $table);
        }
        $this->restoreTo($this->target, null, $dump);

        $this->assertSame(['v_ours'], $this->views($this->target), implode("\n", $this->warnings));
        $this->db->exec('DELETE FROM ' . $this->restored('posts') . ' WHERE ID = 2');
        $this->assertSame(1, $this->rowsIn($this->restored('v_ours')), 'it reads the table of the copy');
        $this->assertCount(2, $this->warnings, implode("\n", $this->warnings));
        $this->assertStringContainsString('it reads "' . $this->theirs . 'posts"', $this->about('v_theirs')[0] ?? '');
        $this->assertStringContainsString('it reads "mysql.' . $this->target . 'posts"', $this->about('v_elsewhere')[0] ?? '');
    }

    /** A name like seq_1_to_5 stands for generated numbers only as long as no table has it. A table is somebody's, whatever its name. */
    public function testATableNamedLikeGeneratedNumbersIsJudgedLikeEveryOther(): void
    {
        $n = random_int(1000000, 9999999);
        $name = $this->db->ident(sprintf('seq_%d_to_%d', $n, $n + 4));
        $table = ($this->onMariaDb() ? 'CREATE OR REPLACE TABLE ' : 'CREATE TABLE ') . "$name (seq BIGINT)";
        try {
            if (!$this->onMariaDb()) {
                $this->db->exec($table);
            }
            $this->db->exec('CREATE VIEW ' . $this->own('v') . " AS SELECT seq FROM $name");
            $dump = $this->dump();
            if ($this->onMariaDb()) {
                $this->restoreTo($this->target, null, $dump);
                $this->assertSame([], $this->warnings);
                $this->assertSame(5, $this->rowsIn($this->restored('v')));
                $this->db->exec($table);
            }
            $this->db->exec('DROP VIEW IF EXISTS ' . $this->restored('v'));
            $this->restoreTo($this->target, null, $dump);
            $this->assertSame([], $this->views($this->target));
            $this->assertCount(1, $this->warnings, implode("\n", $this->warnings));
            $this->assertStringContainsString(sprintf('it reads "seq_%d_to_%d", which does not belong to this site', $n, $n + 4), $this->warnings[0]);
        } finally {
            $this->db->exec("DROP TABLE IF EXISTS $name");
        }
    }

    /**
     * What the server made of a view has the last word. It prints a stored function in quotes, so a dump shows whose it
     * is. In an edited backup the quotes can be missing, and then only the server knows it from a built-in function.
     */
    public function testAViewThatCallsAnotherSitesFunctionIsLeftOut(): void
    {
        $this->db->exec('CREATE FUNCTION ' . $this->neighbour('fn') . ' (x BIGINT) RETURNS BIGINT READS SQL DATA RETURN (SELECT MAX(ID) FROM ' . $this->neighbour('posts') . ')');
        $this->db->exec('CREATE FUNCTION ' . $this->own('fn') . ' (x BIGINT) RETURNS BIGINT DETERMINISTIC RETURN x + 1');
        foreach (['v_ours', 'v_ours_bare', 'v_theirs', 'v_theirs_bare'] as $name) {
            $fn = strpos($name, 'theirs') ? $this->neighbour('fn') : $this->own('fn');
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS SELECT $fn(ID) f FROM " . $this->own('posts'));
        }
        $dump = $this->dump();
        $this->editView($dump, $this->prefix . 'v_ours_bare', $this->own('fn'), $this->prefix . 'fn');
        $this->editView($dump, $this->prefix . 'v_theirs_bare', $this->neighbour('fn'), $this->theirs . 'fn');
        foreach ($this->views($this->prefix) as $name) {
            $this->db->exec('DROP VIEW ' . $this->own($name));
        }
        $this->restoreTo($this->prefix, null, $dump);

        $this->assertSame(['v_ours', 'v_ours_bare'], $this->views($this->prefix), implode("\n", $this->warnings));
        $this->assertCount(2, $this->warnings, implode("\n", $this->warnings));
        foreach (['v_theirs', 'v_theirs_bare'] as $i => $name) {
            $this->assertStringContainsString(' ' . $this->prefix . $name . ': it calls "' . $this->theirs . 'fn"', $this->warnings[$i]);
        }
    }

    /** The definition the backup holds is refused before the live view is dropped, so a site keeps the view it has. */
    public function testARefusedViewLeavesTheLiveOneInPlace(): void
    {
        $this->db->exec('CREATE VIEW ' . $this->own('v') . ' AS SELECT ID FROM ' . $this->neighbour('posts'));
        [$m, $reader] = $this->dump();
        $this->db->exec('CREATE OR REPLACE VIEW ' . $this->own('v') . ' AS SELECT ID FROM ' . $this->own('posts') . ' WHERE ID = 1');
        $imp = new DbImporter($this->db, $reader);
        $imp->dropOld($this->swapped($imp, $imp->plan($m, null, $this->prefix, $this->prefix)));
        $this->assertCount(1, $this->warnings, implode("\n", $this->warnings));
        $this->assertSame(1, $this->rowsIn($this->own('v')));
    }

    /** Not being able to read a view says nothing about whose tables it uses, so the warning does not either. */
    public function testAViewWeCannotReadIsNotSaidToUseOtherSites(): void
    {
        $dump = $this->dumpWith([
            'v_comment' => 'select /* mine */ `title` AS `x` from ' . $this->own('posts'),
            'v_number' => 'select `title` AS `x`,1e5from ' . $this->neighbour('posts'), // for the server the number ends where the word begins
        ]);
        $this->restoreTo($this->prefix, null, $dump);
        $this->assertSame(['v_comment', 'v_number'], $this->views($this->prefix), 'the live views stay');
        foreach (['v_comment', 'v_number'] as $i => $name) {
            $this->assertSame([['x' => 'x']], $this->contents($this->own($name)));
            $this->assertStringContainsString('Could not restore view ' . $this->prefix . $name . ': ', $this->warnings[$i] ?? '');
            $this->assertStringContainsString('Recreate the view by hand', $this->warnings[$i]);
            $this->assertStringNotContainsStringIgnoringCase('other site', $this->warnings[$i]);
        }
        $this->assertCount(2, $this->warnings, implode("\n", $this->warnings));
    }

    /** The byte A0 is a space for a server that takes the backup for latin1, so the word from can hide behind it. */
    public function testAViewWithASpaceOfLatin1LeavesTheLiveOneInPlace(): void
    {
        $dump = $this->dumpWith(['v' => "select `title` AS `x`,1\xa0from " . $this->neighbour('posts')]);
        $dump[0]->meta['site']['charset'] = 'latin1';
        $this->restoreTo($this->prefix, null, $dump);
        $this->assertSame(['v'], $this->views($this->prefix), implode("\n", $this->warnings));
        $this->assertSame([['x' => 'x']], $this->contents($this->own('v')));
        $this->assertCount(1, $this->about($this->prefix . 'v: '), implode("\n", $this->warnings));
    }

    /** What the server reads in a view and what we read in it must be the same, however somebody wrote it. */
    public function testAnEditedViewCannotHideWhatItReads(): void
    {
        $this->db->exec('CREATE FUNCTION ' . $this->neighbour('fn') . ' (x BIGINT) RETURNS BIGINT READS SQL DATA RETURN (SELECT MAX(ID) FROM ' . $this->neighbour('posts') . ')');
        $b = $this->neighbour('posts');
        $fn = $this->theirs . 'fn(1)'; // without quotes only the server knows it from a built-in function
        $text = "' DEFINER=a@b'";
        $name = function (string $s): string { return $this->db->ident($this->db->ident($s)); };
        $hostile = [
            'v_number' => "select `title` AS `x`,1e5from $b",
            'v_texts' => "select $text AS `p`,$fn AS `x`,$text AS `q`",
            'v_both' => "select $text AS `p`,`title` AS `x`,1e5from $b where `title` <> $text",
            // a comment ends at the first of its marks for a server that knows no hints
            'v_hint' => "select /*+ INDEX(`p`@`*/ title AS x from {$this->theirs}posts -- `) */ 1 AS `x`",
            // MySQL takes any name for a query, also that of a table elsewhere
            'v_elsewhere' => 'with `information_schema.TABLES` as (select 1 AS `a`) select max(`t`.`TABLE_NAME`) AS `x` from (`information_schema.TABLES` `q` join `information_schema`.`TABLES` `t`)',
            // MariaDB prints the name of a query as it is, without quotes, and reads that again when the view is used
            'v_name' => 'with ' . $name("q as (select '") . " as (select 1 AS `1`) select $fn AS `x`,(with " . $name("' AS a)select 1 AS b,(with r") . ' as (select 1 AS `1`) select 1 AS `1`) AS `y`',
        ];
        $this->restoreTo($this->target, null, $this->dumpWith($hostile));

        $got = [];
        foreach ($this->views($this->target) as $view) {
            $got[$view] = $this->contents($this->restored($view));
        }
        $this->assertSame([], $got, implode("\n", $this->warnings));
        foreach (array_keys($hostile) as $view) {
            $this->assertCount(1, $this->about($this->target . $view . ':'), $view . "\n" . implode("\n", $this->warnings));
        }
        $this->assertCount(count($hostile), $this->warnings);
    }

    /** A view may say anything in its texts, also what looks like the parts the dumper takes out of a definition. */
    public function testAViewComesBackWithTheSameTexts(): void
    {
        $ours = $this->own('posts');
        $here = $this->db->ident((string) $this->db->value('SELECT DATABASE()'));
        $views = [
            'w_definer' => "SELECT ID, title FROM $ours WHERE title <> 'SET DEFINER=root@localhost'",
            'w_whole' => "SELECT ID, 'CREATE DEFINER = `root`@`%` VIEW x' AS t FROM $ours",
            'w_database' => "SELECT ID, 'see $here.`posts`' AS t FROM $ours",
            // in front of a column the name of the database is this table
            'w_alias' => "SELECT $here.ID, p.title FROM $ours $here JOIN $ours p ON p.ID = $here.ID",
        ];
        $before = [];
        foreach ($views as $name => $select) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS $select");
            $before[$name] = [$this->printed($this->own($name)), $this->contents($this->own($name))];
        }
        $this->restoreTo($this->prefix);
        $this->assertSame([], $this->warnings);
        foreach (array_keys($views) as $name) {
            $this->assertSame($before[$name], [$this->printed($this->own($name)), $this->contents($this->own($name))], $name);
        }
        $this->restoreTo($this->target);
        $this->assertSame([], $this->warnings);
        foreach (array_keys($views) as $name) {
            $this->assertSame($before[$name][1], $this->contents($this->restored($name)), $name);
        }
    }

    /** MySQL prints the name in quotes, so it can be anything. For MariaDB only a plain one makes a view that works. */
    public function testAQueryInsideAViewKeepsItsName(): void
    {
        $ours = $this->own('posts');
        if (!$this->knowsWith()) {
            $this->markTestSkipped('This server has no WITH.');
        }
        foreach (array_merge(['q', '2024_sales', "voil\u{e0}"], $this->onMariaDb() ? [] : ['my query', 'a-b', 'order', 'it`s (', '1e5x', 'sales.2024']) as $i => $name) {
            $q = $this->db->ident($name);
            $this->db->exec('CREATE VIEW ' . $this->own('w' . $i) . " AS WITH $q AS (SELECT ID FROM $ours) SELECT $q.ID FROM $q JOIN $ours p ON p.ID = $q.ID");
        }
        $names = $this->views($this->prefix);
        $this->restoreTo($this->target);
        $this->assertSame([], $this->warnings);
        $this->assertSame($names, $this->views($this->target));
        foreach ($names as $name) {
            $this->assertSame([['ID' => '1'], ['ID' => '2']], $this->contents($this->restored($name)), $name);
        }
    }

    /** MySQL 8 prints an index hint as a comment behind the word select. */
    public function testAViewWithAnIndexHintComesBack(): void
    {
        $this->table('items', 'ID BIGINT NOT NULL PRIMARY KEY, a INT, b INT, KEY k1 (a), KEY `k,``2 (` (a, b)');
        $this->db->exec('INSERT INTO ' . $this->own('items') . ' VALUES (1, 5, 5), (2, 6, 6)');
        $ours = $this->own('items');
        $views = [
            'w_one' => "SELECT /*+ INDEX(p PRIMARY) */ p.ID FROM $ours p",
            'w_more' => "SELECT /*+ NO_INDEX(p k1, `k,``2 (`) GROUP_INDEX(p k1) */ p.a FROM $ours p GROUP BY p.a",
            'w_table' => "SELECT /*+ INDEX($ours) */ ID FROM $ours",
            'w_inside' => "SELECT d.ID FROM (SELECT /*+ JOIN_INDEX(p k1) */ p.ID FROM $ours p JOIN $ours q ON q.a = p.a) d UNION SELECT /*+ ORDER_INDEX(z k1) */ z.ID FROM $ours z",
        ];
        $before = [];
        foreach ($views as $name => $select) {
            $this->db->exec('CREATE VIEW ' . $this->own($name) . " AS $select");
            $before[$name] = [$this->printed($this->own($name)), $this->contents($this->own($name))];
        }
        if (strpos($before['w_one'][0], '/*+ INDEX(') === false) {
            $this->markTestSkipped('This server keeps no hints in a view.');
        }
        $this->restoreTo($this->prefix);
        $this->assertSame([], $this->warnings);
        foreach (array_keys($views) as $name) {
            $this->assertSame($before[$name], [$this->printed($this->own($name)), $this->contents($this->own($name))], $name);
        }
        $this->restoreTo($this->target);
        $this->assertSame([], $this->warnings);
        $this->assertSame(array_keys($views), array_values(array_intersect(array_keys($views), $this->views($this->target))));
    }

    /** @dataProvider editedDefinitions */
    public function testAnEditedTableDefinitionIsRefusedBeforeAnythingChanges(string $definition, string $charset = 'utf8mb4'): void
    {
        $this->table('notes', 'a VARCHAR(50)');
        $this->db->exec('INSERT INTO ' . $this->own('notes') . " VALUES ('ours')");
        $dump = $this->dump();
        $dump[0]->meta['site']['charset'] = $charset;
        $dump[0]->tables[$this->prefix . 'notes']['schema'] = $this->put($dump[0], Format::TYPE_DB_SCHEMA, 'db/' . $this->prefix . 'notes/schema.sql',
            'CREATE TABLE `' . DbDumper::TABLE_TOKEN . '` ' . str_replace('THEIRS', $this->theirs . 'posts', $definition) . DbDumper::STMT_END);
        try {
            $this->restoreTo($this->prefix, null, $dump);
            $this->fail('restored as ' . json_encode([$this->db->rows('SHOW CREATE TABLE ' . $this->own('notes')), $this->contents($this->own('notes')), $this->warnings]));
        } catch (DbException $e) {
            $this->assertStringContainsString('Unexpected table definition in the backup of ' . $this->prefix . 'notes', $e->getMessage());
        }
        $this->assertSame([['a' => 'ours']], $this->contents($this->own('notes')));
    }

    public function editedDefinitions(): array
    {
        return [
            'a comment that starts with a control character' => ["(`a` varchar(50) DEFAULT NULL --\x7f'\n) select `title` AS `a` from `THEIRS` -- '\n --\x7f)"],
            'a comment that starts with a space of latin1' => ["(`a` varchar(50) DEFAULT NULL --\xa0'\n) select `title` AS `a` from `THEIRS` -- '\n --\xa0)", 'latin1'],
            'words with spaces of latin1 between them' => ["(`a` varchar(50)) AVG_ROW_LENGTH=1\xa0select\xa0title\xa0a\xa0from\xa0THEIRS", 'latin1'],
            'a number that runs into a reference' => ['(`a` bigint unsigned DEFAULT 1e0references `THEIRS` (`ID`), KEY `a` (`a`))'],
        ];
    }

    /** In gbk a backslash can be the second half of a letter, so the server reads another statement than the one we check. */
    public function testATableWithOptionsOfItsEngineComesBack(): void
    {
        if (!$this->onMariaDb()) {
            $this->markTestSkipped('These options exist on MariaDB only.');
        }
        foreach (["PAGE_COMPRESSED=1 PAGE_COMPRESSION_LEVEL=6", 'WITH SYSTEM VERSIONING', 'PAGE_COMPRESSED=1 PARTITION BY HASH(id) PARTITIONS 2'] as $i => $options) {
            $this->db->exec('CREATE TABLE ' . $this->own("opt$i") . " (id INT NOT NULL PRIMARY KEY, v TEXT) ENGINE=InnoDB $options");
            $this->db->exec('INSERT INTO ' . $this->own("opt$i") . " VALUES (1, 'a'), (2, 'b')");
        }
        $this->restoreTo($this->target);
        $this->assertSame([], $this->warnings);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame($this->contents($this->own("opt$i")), $this->contents($this->restored("opt$i")));
            $printed = function (string $t): string { return (string) preg_replace('/^.*/', '', (string) array_values($this->db->rows("SHOW CREATE TABLE $t")[0])[1], 1); };
            $this->assertSame($printed($this->own("opt$i")), $printed($this->restored("opt$i")));
        }
    }

    /** Views are saved in the order of their names, and any of them can read one that comes later. */
    public function testViewsThatReadLaterViewsComeBackOnAnEmptySite(): void
    {
        $this->db->exec('CREATE VIEW ' . $this->own('v5') . ' AS SELECT ID FROM ' . $this->own('posts'));
        foreach ([4, 3, 2, 1] as $n) {
            $this->db->exec('CREATE VIEW ' . $this->own("v$n") . ' AS SELECT ID FROM ' . $this->own('v' . ($n + 1)));
        }
        // this one can never be made, and one that reads it cannot either
        $this->db->exec('CREATE VIEW ' . $this->own('a_theirs') . ' AS SELECT ID FROM ' . $this->neighbour('posts'));
        $this->db->exec('CREATE VIEW ' . $this->own('a_reads') . ' AS SELECT ID FROM ' . $this->own('a_theirs'));
        $this->restoreTo($this->target);
        $this->assertSame(['v1', 'v2', 'v3', 'v4', 'v5'], $this->views($this->target));
        $this->assertSame($this->contents($this->own('v1')), $this->contents($this->restored('v1')));
        $this->assertCount(2, $this->warnings, implode("\n", $this->warnings));
        $this->assertStringContainsString('does not belong to this site', $this->about('a_theirs:')[0]);
    }

    /** Up to version 0.3.2 a restore could leave a key that points at the replaced table, which was dropped afterwards. */
    public function testAKeyLeftOnADroppedTableIsPointedAtTheRightOne(): void
    {
        $this->shop();
        $before = $this->keys($this->prefix);
        $lost = 'dosya_o_00112233aabbccdd';
        foreach (['wc_download_log' => ['fk_' . $this->prefix . 'wc_download_log_permission_id', 'permission_id', 'woocommerce_downloadable_product_permissions', 'permission_id', 'CASCADE'],
            'plan_item' => [$this->prefix . 'plan_item_ibfk_2', 'post', 'posts', 'ID', 'SET NULL']] as $t => [$name, $col, $parent, $pcol, $rule]) {
            $this->breakKey($t, $name, $col, DbImporter::oldName($this->prefix . $parent), $pcol, $rule);
        }
        // nobody can tell which table this one meant, and the other site's key is not ours to change
        $this->table('stray', 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NULL, KEY post (post)');
        $this->breakKey('stray', null, 'post', $lost, 'ID', 'CASCADE');
        $this->table('likes', 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NULL, KEY post (post)', $this->theirs);
        $this->breakKey('likes', null, 'post', DbImporter::oldName($this->prefix . 'posts'), 'ID', 'CASCADE', $this->theirs);
        $this->assertTrue($this->refused('INSERT INTO ' . $this->own('wc_download_log') . " VALUES (8, '2026-01-02 00:00:00', 2, NULL, '')"), 'the key refuses every row');

        $fixed = (new ForeignKeys($this->db, $this->prefix, function (string $w): void { $this->warnings[] = $w; }))->repairLost();
        sort($fixed);
        $this->assertSame([$this->prefix . 'plan_item', $this->prefix . 'wc_download_log'], $fixed);
        $this->assertSame([], $this->warnings);
        $keys = $this->keys($this->prefix);
        $this->assertStringContainsString($lost, implode("\n", $keys));
        $this->assertSame($before, array_intersect_key($keys, $before));
        $this->assertStringContainsString('dosya_o_', implode("\n", $this->keys($this->theirs)));
        $this->db->exec('DROP TABLE ' . $this->own('stray'));
        $this->db->exec('DROP TABLE ' . $this->neighbour('likes'));
        $this->assertShopWorks($this->prefix);
        $this->assertSame([], (new ForeignKeys($this->db, $this->prefix, function (): void {}))->repairLost(), 'nothing is left to do');
    }

    /** During a restore the replaced table is still there: its keys are the restore's business. */
    public function testAKeyOnAReplacedTableThatIsStillThereIsLeftAlone(): void
    {
        $this->shop();
        $o = DbImporter::oldName($this->prefix . 'posts');
        $this->db->exec('CREATE TABLE ' . $this->db->ident($o) . ' LIKE ' . $this->own('posts'));
        $this->breakKey('plan_item', $this->prefix . 'plan_item_ibfk_2', 'post', $o, 'ID', 'SET NULL');
        $this->assertSame([], (new ForeignKeys($this->db, $this->prefix, function (): void {}))->repairLost());
        $this->assertStringContainsString($o, implode("\n", $this->keys($this->prefix)));
    }

    /** Points a key at a table by a name that may not exist, as the server lets it with the checks off. */
    private function breakKey(string $table, ?string $name, string $column, string $parent, string $parentColumn, string $rule, ?string $prefix = null): void
    {
        $t = $this->db->ident(($prefix ?? $this->prefix) . $table);
        if ($name !== null) {
            $this->db->exec("ALTER TABLE $t DROP FOREIGN KEY " . $this->db->ident($name));
        }
        $this->db->exec("ALTER TABLE $t ADD CONSTRAINT " . $this->db->ident($name ?? ($prefix ?? $this->prefix) . $table . '_k') . " FOREIGN KEY ($column) REFERENCES "
            . $this->db->ident($parent) . " ($parentColumn) ON DELETE $rule");
    }

    public function testRowsAreNotReadInACharsetWeCannotCheck(): void
    {
        $dump = $this->dump();
        $dump[0]->tables[$this->prefix . 'posts']['parts'] = [$this->put($dump[0], Format::TYPE_DB_PART, 'db/' . $this->prefix . 'posts/part-0001.sql',
            'INSERT INTO `' . DbDumper::TABLE_TOKEN . "` (`ID`,`title`) VALUES (1,'\xbf\\'),(2,concat((SELECT MAX(title) FROM " . $this->neighbour('posts') . "),\"'),(3,'\")) -- ');" . DbDumper::STMT_END)];
        try {
            $this->restoreTo($this->prefix, null, $dump, $this->connect($this->prefix, 'gbk'));
            $this->fail('restored as ' . json_encode($this->contents($this->own('posts'))));
        } catch (DbException $e) {
            $this->assertStringContainsString('gbk', $e->getMessage());
        }
        $this->assertSame(['ours 1', 'ours 2'], array_column($this->contents($this->own('posts')), 'title'));
    }

    private function shop(): void
    {
        // what WooCommerce makes: one named constraint, added by ALTER TABLE, whose name carries the prefix
        $this->table('woocommerce_downloadable_product_permissions', 'permission_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            download_id VARCHAR(36) NOT NULL, product_id BIGINT UNSIGNED NOT NULL, order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            order_key VARCHAR(200) NOT NULL, user_email VARCHAR(200) NOT NULL, KEY order_id (order_id)');
        $this->table('wc_download_log', 'download_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, timestamp DATETIME NOT NULL,
            permission_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NULL, user_ip_address VARCHAR(100) NULL DEFAULT \'\',
            KEY permission_id (permission_id), KEY timestamp (timestamp)');
        $this->db->exec('ALTER TABLE ' . $this->own('wc_download_log') . ' ADD CONSTRAINT ' . $this->db->ident('fk_' . $this->prefix . 'wc_download_log_permission_id')
            . ' FOREIGN KEY (permission_id) REFERENCES ' . $this->own('woocommerce_downloadable_product_permissions') . ' (permission_id) ON DELETE CASCADE');
        // a plugin with unnamed keys, a key on two columns and a tree that points at itself
        $this->table('plan', 'a INT NOT NULL, b INT NOT NULL, parent INT NULL, parent_b INT NULL, PRIMARY KEY (a, b), KEY tree (parent, parent_b),
            FOREIGN KEY (parent, parent_b) REFERENCES ' . $this->own('plan') . ' (a, b) ON DELETE SET NULL ON UPDATE CASCADE');
        $this->table('plan_item', 'id INT NOT NULL PRIMARY KEY, a INT NOT NULL, b INT NOT NULL, post BIGINT UNSIGNED NULL, KEY ab (a, b), KEY post (post),
            FOREIGN KEY (a, b) REFERENCES ' . $this->own('plan') . ' (a, b) ON DELETE CASCADE, FOREIGN KEY (post) REFERENCES ' . $this->own('posts') . ' (ID) ON DELETE SET NULL');
        $this->db->exec('INSERT INTO ' . $this->own('woocommerce_downloadable_product_permissions') . " VALUES (1, 'd', 7, 9, 'k', 'a@b.test'), (2, 'e', 7, 9, 'k', 'a@b.test')");
        $this->db->exec('INSERT INTO ' . $this->own('wc_download_log') . " VALUES (1, '2026-01-01 00:00:00', 1, NULL, ''), (2, '2026-01-01 00:00:00', 2, NULL, '')");
        $this->db->exec('INSERT INTO ' . $this->own('plan') . ' VALUES (1, 1, NULL, NULL), (1, 2, 1, 1)');
        $this->db->exec('INSERT INTO ' . $this->own('plan_item') . ' VALUES (1, 1, 1, 1), (2, 1, 2, 2)');
    }

    private function assertShopWorks(string $prefix): void
    {
        $t = function (string $n) use ($prefix): string { return $this->db->ident($prefix . $n); };
        $this->assertFalse($this->refused('INSERT INTO ' . $t('wc_download_log') . " VALUES (3, '2026-01-02 00:00:00', 2, NULL, '')"), 'a row with a parent goes in');
        $this->assertTrue($this->refused('INSERT INTO ' . $t('wc_download_log') . " VALUES (4, '2026-01-02 00:00:00', 99, NULL, '')"), 'a row without one does not');
        $this->assertFalse($this->refused('DELETE FROM ' . $t('woocommerce_downloadable_product_permissions') . ' WHERE permission_id = 2'));
        $this->assertSame(1, $this->rowsIn($t('wc_download_log')), 'the delete cascades');
        $this->assertFalse($this->refused('DELETE FROM ' . $t('posts') . ' WHERE ID = 1'));
        $this->assertNull($this->db->value('SELECT post FROM ' . $t('plan_item') . ' WHERE id = 1'));
        $this->assertFalse($this->refused('DELETE FROM ' . $t('plan') . ' WHERE a = 1 AND b = 1'));
        $this->assertSame(1, $this->rowsIn($t('plan_item')));
        $this->assertNull($this->db->value('SELECT parent FROM ' . $t('plan') . ' WHERE a = 1 AND b = 2'));
    }

    public function testAShopRestoredOnItselfKeepsItsForeignKeys(): void
    {
        $this->shop();
        $before = $this->keys($this->prefix);
        $this->assertCount(4, $before);
        $this->restoreTo($this->prefix);
        $this->assertSame([], $this->warnings);
        $this->assertSame($before, $this->keys($this->prefix), 'the same names, columns, parents and rules');
        $this->assertShopWorks($this->prefix);
        $this->restoreTo($this->prefix);
        $this->assertSame($before, $this->keys($this->prefix), 'and again');
    }

    /** A copy of a shop next to the original: every constraint is remade on the copy's own tables and the original keeps its own. */
    public function testACopyUnderAnotherPrefixGetsItsOwnForeignKeys(): void
    {
        $this->shop();
        $before = $this->keys($this->prefix);
        $this->restoreTo($this->target);
        $this->assertSame([], $this->warnings);
        $this->assertSame($before, $this->keys($this->prefix));
        $copy = $this->keys($this->target);
        $this->assertSame(array_values($before), array_values($copy));
        $this->assertArrayHasKey('fk_' . $this->target . 'wc_download_log_permission_id', $copy, 'the name WooCommerce looks for under the new prefix');
        $this->assertShopWorks($this->target);
        $this->assertSame(2, $this->rowsIn($this->own('wc_download_log')), 'the original did not notice');
    }

    /** Constraint names are one namespace for the whole database: a name another table holds must not cost us the constraint. */
    public function testANameThatIsTakenElsewhereDoesNotLoseTheForeignKey(): void
    {
        $this->table('notes', 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NULL, KEY post (post), CONSTRAINT shared_name FOREIGN KEY (post) REFERENCES '
            . $this->own('posts') . ' (ID) ON DELETE CASCADE');
        $this->db->exec('INSERT INTO ' . $this->own('notes') . ' VALUES (1, 1), (2, 2)');
        $this->restoreTo($this->target);
        $this->assertSame([], $this->warnings);
        $keys = $this->keys($this->target);
        $this->assertSame(['notes(`post`) > `posts`(`ID`) ON DELETE CASCADE'], array_values($keys));
        $this->assertNotSame(['shared_name'], array_keys($keys));
        $this->assertFalse($this->refused('DELETE FROM ' . $this->restored('posts') . ' WHERE ID = 1'));
        $this->assertSame(1, $this->rowsIn($this->restored('notes')));
    }

    /** A table made after the backup is not touched by the restore, but the rename of its parent would take its constraint along. */
    public function testATableThatIsNotInTheBackupStillPointsAtTheRestoredTable(): void
    {
        [$m, $reader] = $this->dump();
        $this->table('later', 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NULL, KEY post (post), CONSTRAINT '
            . $this->db->ident('fk_' . $this->prefix . 'later') . ' FOREIGN KEY (post) REFERENCES ' . $this->own('posts') . ' (ID) ON DELETE CASCADE ON UPDATE SET NULL');
        $this->db->exec('INSERT INTO ' . $this->own('later') . ' VALUES (1, 1)');
        $before = $this->keys($this->prefix);
        $imp = new DbImporter($this->db, $reader);
        $imp->dropOld($this->swapped($imp, $imp->plan($m, null, $this->prefix, $this->prefix)));
        $this->assertSame([], $this->warnings);
        $this->assertSame($before, $this->keys($this->prefix));
        $this->assertFalse($this->refused('INSERT INTO ' . $this->own('later') . ' VALUES (2, 2)'));
        $this->assertFalse($this->refused('DELETE FROM ' . $this->own('posts') . ' WHERE ID = 1'));
        $this->assertSame(1, $this->rowsIn($this->own('later')));
    }

    /** Their table is not ours to alter, so the admin is told what the rename did to it. */
    public function testAnotherSitesTableThatPointsAtOursIsNamedInAWarning(): void
    {
        $this->table('likes', 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NULL, KEY post (post), CONSTRAINT '
            . $this->db->ident('fk_' . $this->theirs . 'likes') . ' FOREIGN KEY (post) REFERENCES ' . $this->own('posts') . ' (ID)', $this->theirs);
        $this->restoreTo($this->prefix);
        $this->assertCount(1, $this->warnings, implode("\n", $this->warnings));
        $this->assertStringContainsString('"' . $this->theirs . 'likes"', $this->warnings[0]);
        $this->assertStringContainsString('"' . $this->prefix . 'posts"', $this->warnings[0]);
    }

    public function testRestoringOneTableKeepsItsForeignKeyToTheLiveParent(): void
    {
        $this->shop();
        $before = $this->keys($this->prefix);
        $this->restoreTo($this->prefix, [$this->prefix . 'wc_download_log']);
        $this->assertSame([], $this->warnings);
        $this->assertSame($before, $this->keys($this->prefix));
        $this->restoreTo($this->prefix, [$this->prefix . 'woocommerce_downloadable_product_permissions', $this->prefix . 'plan']);
        $this->assertSame([], $this->warnings);
        $this->assertSame($before, $this->keys($this->prefix), 'the children that were not restored point at the restored parent');
        $this->assertShopWorks($this->prefix);
    }

    /** A constraint to a table that is nowhere on this site would refuse every later write. */
    public function testAForeignKeyToATableThatIsNotOnThisSiteIsLeftOut(): void
    {
        $this->shop();
        $this->restoreTo($this->target, [$this->prefix . 'wc_download_log']);
        $this->assertSame([], $this->keys($this->target));
        $this->assertCount(1, $this->warnings, implode("\n", $this->warnings));
        $this->assertStringContainsString($this->target . 'woocommerce_downloadable_product_permissions', $this->warnings[0]);
        $this->assertFalse($this->refused('INSERT INTO ' . $this->restored('wc_download_log') . " VALUES (9, '2026-01-02 00:00:00', 99, NULL, '')"));
    }

    /** The process died right after the tables were renamed, so the cursor of that step was never saved. */
    public function testForeignKeysAndViewsAreMadeWhenTheSwapStepIsRepeated(): void
    {
        $this->shop();
        $this->db->exec('CREATE VIEW ' . $this->own('v') . ' AS SELECT ID FROM ' . $this->own('posts'));
        $before = $this->keys($this->prefix);
        [$m, $reader] = $this->dump();
        $imp = new DbImporter($this->db, $reader);
        $c = $this->swapped($imp, $imp->plan($m, null, $this->prefix, $this->prefix));
        // as if nothing after the rename had happened
        foreach (['wc_download_log' => 'fk_' . $this->prefix . 'wc_download_log_permission_id', 'plan' => $this->prefix . 'plan_ibfk_1'] as $t => $name) {
            $this->db->exec('ALTER TABLE ' . $this->own($t) . ' DROP FOREIGN KEY ' . $this->db->ident($name));
        }
        $this->db->exec('DROP VIEW ' . $this->own('v'));
        $imp->finishSwap($c, function (string $w): void { $this->warnings[] = $w; });
        $imp->finishSwap($c, function (string $w): void { $this->warnings[] = $w; });
        $imp->dropOld($c);
        $this->assertSame([], $this->warnings);
        $this->assertSame($before, $this->keys($this->prefix));
        $this->assertSame(['v'], $this->views($this->prefix));
        $this->assertShopWorks($this->prefix);
    }

    /** Shadow tables made by the version before this one still carry their constraints, pointing at the live tables. */
    public function testARestoreBegunByAnEarlierVersionIsPutRight(): void
    {
        $this->shop();
        $this->table('spy', 'id INT NOT NULL PRIMARY KEY, post BIGINT UNSIGNED NULL, KEY post (post), CONSTRAINT spy_theirs FOREIGN KEY (post) REFERENCES '
            . $this->neighbour('posts') . ' (ID) ON DELETE CASCADE');
        [$m, $reader] = $this->dump();
        $imp = new DbImporter($this->db, $reader);
        $c = $imp->plan($m, null, $this->prefix, $this->target);
        unset($c['keyed'], $c['unnamed']);
        do { $c = $imp->import($c, Budget::unlimited()); } while (empty($c['done']));
        $this->assertArrayNotHasKey('keyed', $c);
        // the earlier importer created each table with its constraints as the backup has them
        $log = $this->db->ident(DbImporter::shadowName($this->target . 'wc_download_log'));
        $this->db->exec("ALTER TABLE $log ADD CONSTRAINT old_way FOREIGN KEY (permission_id) REFERENCES "
            . $this->own('woocommerce_downloadable_product_permissions') . ' (permission_id) ON DELETE CASCADE');
        $spy = $this->db->ident(DbImporter::shadowName($this->target . 'spy'));
        $this->db->exec("ALTER TABLE $spy ADD CONSTRAINT old_spy FOREIGN KEY (post) REFERENCES " . $this->neighbour('posts') . ' (ID) ON DELETE CASCADE');
        do { $c = $imp->transform($c, [], Budget::unlimited(), function (): void {}); } while ($c['tr']['stage'] !== 'done');
        $c = $imp->swap($c);
        $imp->finishSwap($c, function (string $w): void { $this->warnings[] = $w; });
        $imp->dropOld($c);
        foreach ($this->keys($this->target) as $name => $key) {
            $this->assertStringNotContainsString($this->theirs, $key, $name);
            $this->assertStringNotContainsString($this->prefix, $key, $name);
            $this->assertStringNotContainsString('dosya_', $key, $name);
        }
        $this->assertNotSame([], $this->about('spy'));
        $this->assertShopWorks($this->target);
    }

    public function testASequenceOfAnotherSiteIsRefusedBeforeAnythingChanges(): void
    {
        if (stripos($this->db->serverVersion(), 'mariadb') === false) {
            $this->markTestSkipped('only MariaDB has sequences');
        }
        $this->db->exec('CREATE SEQUENCE ' . $this->neighbour('seq'));
        $this->db->exec('CREATE SEQUENCE ' . $this->own('seq') . ' START WITH 100');
        $this->table('orders', 'id BIGINT NOT NULL DEFAULT nextval(' . $this->own('seq') . ') PRIMARY KEY, x INT');
        $this->db->exec('INSERT INTO ' . $this->own('orders') . ' (x) VALUES (1)');
        // our own sequence comes back
        $this->restoreTo($this->prefix);
        $this->assertSame([], $this->warnings);
        $this->db->exec('INSERT INTO ' . $this->own('orders') . ' (x) VALUES (2)');
        $this->assertSame(2, $this->rowsIn($this->own('orders')));

        $this->db->exec('ALTER TABLE ' . $this->own('orders') . ' ALTER COLUMN id SET DEFAULT nextval(' . $this->neighbour('seq') . ')');
        try {
            $this->restoreTo($this->prefix);
            $this->fail('expected the table to be refused');
        } catch (DbException $e) {
            $this->assertStringContainsString($this->prefix . 'orders', $e->getMessage());
            $this->assertStringContainsString('"' . $this->theirs . 'seq"', $e->getMessage());
        }
        $this->assertSame(2, $this->rowsIn($this->own('orders')));
    }
}
