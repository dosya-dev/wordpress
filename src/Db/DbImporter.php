<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI).
namespace Dosya\Backup\Db;

use Dosya\Backup\Archive\BackupReader;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Support\Budget;

final class DbImporter
{
    private const CORE_META = '(capabilities|user_level|user-settings|user-settings-time|dashboard_quick_press_last_post_id|media_library_mode|persisted_preferences)';

    private Db $db;
    private BackupReader $reader;

    public function __construct(Db $db, BackupReader $reader)
    {
        $this->db = $db;
        $this->reader = $reader;
    }

    public static function shadowName(string $table): string { return 'dosya_t_' . substr(md5($table), 0, 16); }
    public static function oldName(string $table): string { return 'dosya_o_' . substr(md5($table), 0, 16); }

    /**
     * Triggers are not a kind here: a trigger body is arbitrary SQL that runs
     * as the database user on every matching write, including the restore's
     * own writes right after the swap. finishSwap() skips them.
     */
    private const DDL_SHAPES = [
        'view' => '/^CREATE\s+(OR\s+REPLACE\s+)?(ALGORITHM\s*=\s*\w+\s+)?(SQL\s+SECURITY\s+\w+\s+)?VIEW\s/i',
    ];

    /**
     * The statements of a schema or view file, refused unless the file holds
     * exactly the one statement of that kind the dumper writes. Anything else
     * between the markers (an UPDATE on wp_users, a second statement, a CREATE
     * TABLE ... SELECT) would otherwise run as the database user during a
     * routine-looking restore. A table must match DumpGrammar::isDumpedCreateTable
     * as a whole, not just its first words. $charset is what the server takes the
     * statement for: outside utf8 it can see a space where we see a letter.
     */
    public static function ddlStatements(string $sql, string $kind, string $table, string $charset = 'utf8mb4'): array
    {
        $stmts = DbDumper::splitStatements($sql);
        $ok = count($stmts) === 1 && ($kind === 'table'
            ? DumpGrammar::isDumpedCreateTable(ltrim($stmts[0]))
            : isset(self::DDL_SHAPES[$kind]) && preg_match(self::DDL_SHAPES[$kind], ltrim($stmts[0])) === 1)
            && (stripos($charset, 'utf8') === 0 || !DumpGrammar::hasLatin1Space($stmts[0]));
        if (!$ok) {
            throw new DbException('Unexpected ' . $kind . ' definition in the backup of ' . $table);
        }
        return $stmts;
    }

    /** Refuses a data statement unless it is exactly an INSERT the dumper writes (DumpGrammar::isDumpedInsert). */
    public static function assertDumpedInsert(string $stmt, string $table): void
    {
        if (!DumpGrammar::isDumpedInsert($stmt)) {
            throw new DbException('Unexpected statement in the backup of ' . $table);
        }
    }

    /**
     * Refuses a view definition whose own name (the one the server would create)
     * is not the manifest's view: a manifest key under this install's prefix
     * must not carry `CREATE VIEW b_posts ...` for another install in the body.
     * Table files need no such check: their CREATE and INSERT name the dumper's
     * token and only ever reach the shadow table (DumpGrammar).
     */
    public static function assertDdlTargets(string $stmt, string $expected, string $manifestName): void
    {
        $actual = DumpGrammar::dumpedViewName(ltrim($stmt));
        if ($actual === null || $actual !== $expected) {
            throw new DbException(sprintf(
                'The view definition in the backup of %s names %s instead; the backup is not consistent and this view was not restored.',
                $manifestName,
                $actual === null ? 'no view' : '"' . $actual . '"'
            ));
        }
    }

    public static function mapName(string $name, string $old, string $new): string
    {
        return strncmp($name, $old, strlen($old)) === 0 ? $new . substr($name, strlen($old)) : $name;
    }

    /** The plugin's own state, by table name without the prefix. A backup never dumps it (BackupJob). */
    public const PLUGIN_STATE_TABLES = ['dosya_jobs'];

    /**
     * Whether $new names the plugin's own state on this site. It is never
     * restored from an archive: the jobs table holds the running restore and
     * the next queued jobs, so an archive that carried one could swap in a
     * queued restore with a plan of its own that never went through
     * RestorePlan (no protected paths, any prefix) and the scheduler would run
     * it next. Compared without case, since
     * MySQL folds table names on case-insensitive file systems.
     */
    public static function isPluginState(string $new, string $prefix): bool
    {
        foreach (self::PLUGIN_STATE_TABLES as $t) {
            if (strcasecmp($new, $prefix . $t) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The one entry to every statement the importer runs. Every name the
     * archive gives, and every shadow/old name derived from it, must belong to
     * this install's prefix (TableNames);
     * the plan is refused whole before a single DROP, CREATE or RENAME.
     */
    public function plan(Manifest $m, ?array $onlyTables, string $oldPrefix, string $newPrefix): array
    {
        TableNames::assertRestorable($m, $oldPrefix, $newPrefix);
        $tables = [];
        foreach ($m->tables as $old => $t) {
            if (($onlyTables !== null && !in_array($old, $onlyTables, true)) || $t['schema'] === null) {
                continue;
            }
            $new = self::mapName($old, $oldPrefix, $newPrefix);
            if (self::isPluginState($new, $newPrefix)) {
                continue;
            }
            $tables[] = ['old' => $old, 'new' => $new, 'shadow' => self::shadowName($new), 'schema' => $t['schema'], 'parts' => $t['parts']];
        }
        $views = [];
        foreach ($onlyTables === null ? $m->views : [] as $name => $loc) {
            if (!self::isPluginState(self::mapName((string) $name, $oldPrefix, $newPrefix), $newPrefix)) {
                $views[$name] = $loc;
            }
        }
        return ['tables' => $tables, 'views' => $views, 'triggers' => $onlyTables === null ? $m->triggers : [],
            'old_prefix' => $oldPrefix, 'new_prefix' => $newPrefix, 'keyed' => [], 'unnamed' => [], 'i' => 0, 'part' => 0, 'created' => false, 'count' => 0,
            'checked' => false, 'collations' => [], 'charset' => $m->meta['site']['charset'] ?? null, 'done' => false, 'tr' => null, 'swapped' => null];
    }

    public function import(array $c, Budget $b): array
    {
        return $this->withCharset($c, function () use ($c, $b): array { return $this->doImport($c, $b); });
    }

    private function doImport(array $c, Budget $b): array
    {
        $supported = null;
        $progressed = false;
        while ($c['i'] < count($c['tables'])) {
            if ($progressed && $b->exhausted()) {
                $c['checked'] = false;
                return $c;
            }
            $progressed = true;
            $t = $c['tables'][$c['i']];
            $shadow = $this->db->ident($t['shadow']);
            if (!$c['created']) {
                $supported = $supported ?? Collation::supported($this->db->rows('SHOW COLLATION'));
                $this->db->exec('DROP TABLE IF EXISTS ' . $shadow);
                [$stmt, $keys, $sequences] = $this->definition($t);
                $this->assertOwnSequences($sequences, $t['old'], $c['new_prefix']);
                // finishSwap() makes the foreign keys; a cursor of an earlier version has no list and gets every table looked at
                if ($keys && isset($c['keyed'])) {
                    $c['keyed'][] = $c['i'];
                }
                [$stmt, $subs] = Collation::rewrite(str_replace('`' . DbDumper::TABLE_TOKEN . '`', $shadow, $stmt), $supported);
                $c['collations'] = array_merge($c['collations'], $subs);
                try {
                    $this->db->exec($stmt);
                } catch (DbException $e) {
                    // the names of checks are unique in the whole database for MySQL 8, and the live table still has them
                    $unnamed = DumpGrammar::withoutCheckNames($stmt);
                    if ($unnamed === $stmt) {
                        throw $e;
                    }
                    $this->db->exec($unnamed);
                    $c['unnamed'][] = $c['i']; // finishSwap() says so
                }
                $c['created'] = true;
                $c['part'] = 0;
                $c['count'] = 0;
                $c['checked'] = true;
                continue;
            }
            $unique = Schema::hasUniqueKey($this->db, $t['shadow']);
            if (!$c['checked']) {
                if (!$unique && (int) $this->db->value('SELECT COUNT(*) FROM ' . $shadow) !== (int) $c['count']) {
                    $this->db->exec('TRUNCATE TABLE ' . $shadow);
                    $c['part'] = 0;
                    $c['count'] = 0;
                }
                $c['checked'] = true;
            }
            if ($c['part'] < count($t['parts'])) {
                $head = 'INSERT INTO `' . DbDumper::TABLE_TOKEN . '`';
                $verb = $unique ? 'REPLACE INTO ' : 'INSERT INTO ';
                $bits = array_column(array_filter(Schema::columns($this->db, $t['shadow']), function (array $col): bool { return $col['bit']; }), 'name');
                foreach (DbDumper::splitStatements($this->reader->readAll($t['parts'][$c['part']])) as $stmt) {
                    self::assertDumpedInsert($stmt, $t['old']);
                    $stmt = $bits ? DumpGrammar::withBitsAsNumbers($stmt, $bits) : $stmt;
                    $c['count'] += $this->db->exec($verb . $shadow . substr($stmt, strlen($head)));
                }
                $c['part']++;
                continue;
            }
            $c['i']++;
            $c['created'] = false;
        }
        $c['done'] = true;
        return $c;
    }

    /**
     * The one statement of a table's schema file without its foreign keys, those keys, and the sequences it draws from.
     *
     * @return array{0:string,1:array[],2:array[]}
     */
    private function definition(array $t): array
    {
        $stmt = ltrim(self::ddlStatements($this->reader->readAll($t['schema']), 'table', $t['old'], $this->db->charset())[0]);
        $split = DumpGrammar::splitForeignKeys($stmt);
        $sequences = DumpGrammar::sequences($stmt);
        if ($split === null || $sequences === null) { // ddlStatements() refuses such a definition already
            throw new DbException('Unexpected table definition in the backup of ' . $t['old']);
        }
        return [$split[0], $split[1], $sequences];
    }

    /** A column default can draw from a sequence, which is a table of its own: only one of this site will do. */
    private function assertOwnSequences(array $sequences, string $table, string $prefix): void
    {
        foreach ($sequences as [$database, $name]) {
            $here = $database === (string) $this->db->value('SELECT DATABASE()');
            if (!$here || !TableNames::isOwn($name, $prefix)) {
                throw new DbException(sprintf(
                    'The table %s in the backup takes its numbers from the sequence %s, which does not belong to this site (table prefix %s). The restore was stopped before anything changed.',
                    $table,
                    TableNames::show(($here ? '' : $database . '.') . $name),
                    TableNames::show($prefix)
                ));
            }
        }
    }

    public function transform(array $c, array $pairs, Budget $b, callable $warn): array
    {
        return $this->withCharset($c, function () use ($c, $pairs, $b, $warn): array { return $this->doTransform($c, $pairs, $b, $warn); });
    }

    private function doTransform(array $c, array $pairs, Budget $b, callable $warn): array
    {
        $tr = $c['tr'] ?? ['stage' => 'prefix', 'sr' => null];
        if ($tr['stage'] === 'prefix') {
            if ($c['old_prefix'] !== $c['new_prefix']) {
                $this->renamePrefixedKeys($c);
            }
            $tr['stage'] = 'replace';
        }
        if ($tr['stage'] === 'replace') {
            if ($pairs) {
                $tr['sr'] = (new SearchReplace($this->db))->run($tr['sr'] ?? SearchReplace::start(array_column($c['tables'], 'shadow')), $pairs, $b, $warn);
                if (empty($tr['sr']['done'])) {
                    $c['tr'] = $tr;
                    return $c;
                }
            }
            $tr['stage'] = 'done';
        }
        $c['tr'] = $tr;
        return $c;
    }

    /** Puts the imported tables in place of the live ones, all at once. finishSwap() makes what depends on their names. */
    public function swap(array $c): array
    {
        return $this->withCharset($c, function () use ($c): array { return $this->doSwap($c); });
    }

    /** @return array<string,string> name => type of every table and view in the database */
    private function live(): array
    {
        $live = [];
        foreach ($this->db->rows('SHOW FULL TABLES') as $r) {
            [$n, $type] = array_values($r);
            $live[$n] = $type;
        }
        return $live;
    }

    private function doSwap(array $c): array
    {
        $live = $this->live();
        foreach ($c['tables'] as $t) {
            if (!isset($live[$t['shadow']])) {
                throw new DbException('The database import is incomplete for ' . $t['old']);
            }
        }
        $renames = [];
        $old = [];
        foreach ($c['tables'] as $t) {
            if (isset($live[$t['new']])) {
                if ($live[$t['new']] === 'VIEW') {
                    $this->db->exec('DROP VIEW ' . $this->db->ident($t['new']));
                } else {
                    $o = self::oldName($t['new']);
                    $this->db->exec('DROP TABLE IF EXISTS ' . $this->db->ident($o));
                    $renames[] = $this->db->ident($t['new']) . ' TO ' . $this->db->ident($o);
                    $old[] = $o;
                }
            }
            $renames[] = $this->db->ident($t['shadow']) . ' TO ' . $this->db->ident($t['new']);
        }
        if ($renames) {
            $this->db->exec('RENAME TABLE ' . implode(', ', $renames));
        }
        $c['swapped'] = $old;
        return $c;
    }

    /**
     * What can only be made once the restored tables have their names: foreign keys and views. The tables are live by
     * now, so nothing here may fail the restore: what cannot be made is a warning. It may run twice, when the process
     * died after the swap and its step is repeated. The least important warnings come last: the page shows the first.
     */
    public function finishSwap(array $c, callable $warn): void
    {
        try {
            $this->withCharset($c, function () use ($c, $warn): array {
                $this->restoreForeignKeys($c, $warn);
                return $c;
            });
        } catch (\Throwable $e) {
            $warn('Could not restore the foreign keys: ' . $e->getMessage());
        }
        if ($c['triggers']) {
            $warn(sprintf(
                'Skipped %d database trigger(s) from the backup (%s): a restored trigger runs SQL from the backup file on every write. Recreate them by hand if the site needs them.',
                count($c['triggers']),
                implode(', ', array_slice(array_map('strval', array_keys($c['triggers'])), 0, 5)) . (count($c['triggers']) > 5 ? ', ...' : '')
            ));
        }
        try {
            $this->withCharset($c, function () use ($c, $warn): array {
                $this->restoreViews($c, $warn);
                return $c;
            });
        } catch (\Throwable $e) {
            $warn('Could not restore the views: ' . $e->getMessage());
        }
        try {
            $this->withCharset($c, function () use ($c, $warn): array {
                $this->compareCheckNames($c, $warn);
                return $c;
            });
        } catch (\Throwable $e) {
            $warn('Could not compare the names of the CHECK rules: ' . $e->getMessage());
        }
    }

    /**
     * Says which of the tables made without the names of their checks have new ones now. The server names such a check
     * after its table, so one that never got a name from anybody has the same name again.
     */
    private function compareCheckNames(array $c, callable $warn): void
    {
        foreach ($c['unnamed'] ?? [] as $i) {
            $t = $c['tables'][$i];
            $now = array_flip(array_map('strtolower', self::checkNames(DbDumper::tableDefinition($this->db, $t['new']))));
            $gone = array_filter(self::checkNames($this->definition($t)[0]), function (string $name) use ($t, $now): bool {
                return !isset($now[strtolower(self::mapName($name, $t['old'] . '_chk_', $t['new'] . '_chk_'))]);
            });
            if ($gone) {
                $warn(sprintf(
                    'Some CHECK rules of the table %s have new names now (before: %s). The database allows each name only once, and these were still in use during the restore. The rules work as before and no data is missing. You only need to know this if a plugin later says that it cannot find one of them.',
                    $t['new'],
                    implode(', ', array_map([TableNames::class, 'show'], array_slice($gone, 0, 5))) . (count($gone) > 5 ? ', ...' : '')
                ));
            }
        }
    }

    /** @return string[] the names a table definition gives its checks */
    private static function checkNames(string $definition): array
    {
        $names = [];
        $toks = DumpGrammar::lex($definition) ?? [];
        foreach ($toks as $i => $tok) {
            if ($i > 1 && $tok === ['w', 'CHECK'] && $toks[$i - 1][0] === 'i' && $toks[$i - 2] === ['w', 'CONSTRAINT']) {
                $names[] = DumpGrammar::unquote($toks[$i - 1][1]);
            }
        }
        return $names;
    }

    private function restoreForeignKeys(array $c, callable $warn): void
    {
        $replaced = [];
        foreach ($c['tables'] as $t) {
            $o = self::oldName($t['new']);
            if (in_array($o, $c['swapped'], true)) {
                $replaced[$o] = $t['new'];
            }
        }
        $live = $this->live();
        $fk = new ForeignKeys($this->db, $c['new_prefix'], $warn);
        $fk->afterRename($replaced, array_column($c['tables'], 'new'));
        foreach ($c['keyed'] ?? array_keys($c['tables']) as $i) {
            $t = $c['tables'][$i];
            try {
                $keys = $this->definition($t)[1];
            } catch (\Throwable $e) {
                $warn(sprintf('Could not restore the foreign keys of %s: %s', $t['new'], $e->getMessage()));
                continue;
            }
            foreach ($keys as $key) {
                $fk->add($t['new'], $t['old'], $key, self::mapName($key['table'], $c['old_prefix'], $c['new_prefix']), $live);
            }
        }
    }

    private function restoreViews(array $c, callable $warn): void
    {
        // MariaDB names the database in front of every table of some views, and earlier versions left that in the backup
        $database = (string) $this->db->value('SELECT DATABASE()');
        // a view can read one that comes later in the backup: what fails is tried again as long as any other one worked
        $left = $c['views'];
        do {
            $before = count($left);
            $errors = [];
            $left = $this->makeViews($left, $c, $database, $errors);
        } while ($left && count($left) < $before);
        foreach ($errors as $error) {
            $warn($error);
        }
    }

    /** @return array<string,array> the views that could not be made, $errors says why */
    private function makeViews(array $views, array $c, string $database, array &$errors): array
    {
        $left = [];
        foreach ($views as $name => $loc) {
            $newName = self::mapName((string) $name, $c['old_prefix'], $c['new_prefix']);
            try {
                TableNames::assertOwn((string) $name, $newName, $c['new_prefix'], 'view');
                $stmt = DumpGrammar::withoutDatabase(ltrim(self::ddlStatements($this->reader->readAll($loc), 'view', (string) $name, $this->db->charset())[0]), $database);
                if ($c['old_prefix'] !== $c['new_prefix']) {
                    $stmt = str_replace('`' . $c['old_prefix'], '`' . $c['new_prefix'], $stmt);
                }
                // the name inside the CREATE VIEW is what the server creates: it must be the manifest's view, not another install's
                self::assertDdlTargets($stmt, $newName, (string) $name);
                $this->assertReadsOwn($stmt, $c['new_prefix']);
                $this->db->exec('DROP VIEW IF EXISTS ' . $this->db->ident($newName));
                $this->db->exec($stmt);
                $this->assertServerReadsOwn($newName, $c['new_prefix']);
            } catch (\Throwable $e) {
                $errors[] = sprintf('Could not restore view %s: %s', $newName, $e->getMessage());
                $left[$name] = $loc;
            }
        }
        return $left;
    }

    /** Tables MariaDB makes up when they are read: seq_1_to_10 is the numbers from 1 to 10. */
    private const NUMBERS = '/^seq_\d+_to_\d+(?:_step_\d+)?$/D';

    /**
     * Refuses a view that reads a table or calls a stored function of anyone else. The server lets a view read whatever
     * the database user can, so on a shared database a backup of one site could show, and through an updatable view
     * change, the rows of the other.
     */
    private function assertReadsOwn(string $stmt, string $prefix): void
    {
        $reads = ViewReads::of($stmt);
        if ($reads === null || !$this->keepsNames($reads['with'])) {
            throw new DbException('its definition has a part we cannot read, so we cannot tell which tables it uses. Recreate the view by hand if the site needs it.');
        }
        $other = self::readsOther($reads, $prefix, [$this, 'exists']);
        if ($other !== null) {
            throw new DbException(sprintf('it %s, which does not belong to this site (table prefix %s).', $other, TableNames::show($prefix)));
        }
    }

    /**
     * What a view reads that is not this site's, as "reads other.table" or "calls fn", or null.
     *
     * @param array $reads ViewReads::of()
     * @param callable $exists whether the database has a table of that name
     */
    public static function readsOther(array $reads, string $prefix, callable $exists): ?string
    {
        $names = [];
        foreach ($reads['tables'] as $t) {
            // a query the view names for itself, or generated numbers, unless a table has that name too
            $made = in_array(strtolower($t), $reads['with'], true) || preg_match(self::NUMBERS, $t) === 1;
            if (!$made || $exists($t)) {
                $names[$t] = 'reads';
            }
        }
        foreach ($names + array_fill_keys($reads['functions'], 'calls') as $name => $does) {
            if (!TableNames::isOwn((string) $name, $prefix)) {
                return $does . ' ' . TableNames::show((string) $name);
            }
        }
        return null;
    }

    /**
     * Whether the server keeps the names a view gives its own queries for what they are. MariaDB writes them down
     * without quotes and reads that text whenever the view is used, so there a bracket in a name would become SQL.
     */
    private function keepsNames(array $names): bool
    {
        // MariaDB says who it is, and it alone runs what stands in such a comment
        return preg_grep('/^[a-z0-9_$\x80-\xff]+$/D', $names, PREG_GREP_INVERT) === []
            || (int) $this->db->value("SELECT VERSION() LIKE '%MariaDB%' OR 1 /*M! + 1 */ = 2") === 0;
    }

    /** The same question for what the server made of it: only there does a stored function look different from a built-in one. */
    private function assertServerReadsOwn(string $view, string $prefix): void
    {
        try {
            $this->assertReadsOwn(DbDumper::viewDefinition($this->db, $view), $prefix);
        } catch (\Throwable $e) {
            $this->db->exec('DROP VIEW IF EXISTS ' . $this->db->ident($view));
            throw $e;
        }
    }

    public function exists(string $table): bool
    {
        foreach (array_keys($this->live()) as $name) {
            if (strcasecmp((string) $name, $table) === 0) {
                return true;
            }
        }
        return false;
    }

    /** Runs $body on the dump's connection charset and puts the caller's charset back afterwards, so WordPress keeps its own. */
    private function withCharset(array $c, callable $body): array
    {
        $prev = $this->db->charset();
        try {
            $this->applyCharset($c);
            return $body();
        } finally {
            if ($this->db->charset() !== $prev) {
                $this->db->setCharset($prev);
            }
        }
    }

    private function applyCharset(array $c): void
    {
        $cs = strtolower((string) ($c['charset'] ?? $this->db->charset()));
        // in gbk and its like a backslash can be half of a letter, and the server would run other statements than we checked
        if (!in_array($cs, ['utf8mb4', 'utf8mb3', 'utf8', 'latin1'], true)) {
            throw new DbException('Unsupported dump charset: ' . $cs);
        }
        if (isset($c['charset'])) {
            $this->db->setCharset($cs);
        }
    }

    public function dropOld(array $c): void
    {
        foreach ($c['swapped'] ?? [] as $o) {
            $this->db->exec('DROP TABLE IF EXISTS ' . $this->db->ident($o));
        }
    }

    public function dropShadows(array $c): void
    {
        foreach ($c['tables'] as $t) {
            $this->db->exec('DROP TABLE IF EXISTS ' . $this->db->ident($t['shadow']));
        }
    }

    private function renamePrefixedKeys(array $c): void
    {
        $old = $c['old_prefix'];
        $new = $c['new_prefix'];
        $metaRe = '/^' . preg_quote($old, '/') . '(\d+_)?' . self::CORE_META . '$/';
        foreach ($c['tables'] as $t) {
            $shadow = $this->db->ident($t['shadow']);
            if (preg_match('/^' . preg_quote($new, '/') . '(\d+_)?options$/', $t['new'], $mm) === 1) {
                $site = $mm[1] ?? '';
                $this->db->exec("UPDATE $shadow SET option_name = " . $this->db->quote($new . $site . 'user_roles')
                    . ' WHERE option_name = ' . $this->db->quote($old . $site . 'user_roles'));
            } elseif ($t['new'] === $new . 'usermeta') {
                foreach ($this->db->rows("SELECT DISTINCT meta_key FROM $shadow WHERE meta_key LIKE " . $this->db->quote(Escape::like($old) . '%')) as $r) {
                    $k = (string) $r['meta_key'];
                    if (preg_match($metaRe, $k) === 1) {
                        $this->db->exec("UPDATE $shadow SET meta_key = " . $this->db->quote($new . substr($k, strlen($old)))
                            . ' WHERE meta_key = ' . $this->db->quote($k));
                    }
                }
            }
        }
    }
}
