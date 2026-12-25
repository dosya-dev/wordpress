<?php
namespace Dosya\Backup\Db;

/**
 * The exact shapes of the statements DbDumper writes, checked before a restore
 * runs them. A backup archive is untrusted input: a prefix check alone let
 * `INSERT INTO <token> SELECT ... FROM wp_users` or `CREATE TABLE <token> (...)
 * AS SELECT ...` through.
 *
 * Both checks assume the session the importer runs in: Db::SESSION_SQL sets a
 * sql_mode without ANSI_QUOTES or NO_BACKSLASH_ESCAPES, so a backslash escapes
 * the next byte inside '...' and `...` is the only identifier quote.
 */
final class DumpGrammar
{
    private const INSERT_HEAD = 'INSERT INTO `' . DbDumper::TABLE_TOKEN . '` (';
    private const VALUES = ') VALUES ';
    private const DIGITS = '0123456789';
    private const HEX = '0123456789abcdefABCDEF';
    private const WS = " \t\r\n";

    /**
     * True only for what dumpRows() writes:
     *   INSERT INTO `<token>` (`c1`,`c2`,...) VALUES (v,v,...),(v,v,...)[;]
     * where every v is NULL, an integer (-?[0-9]+), 0x<hex>, or a single-quoted
     * string whose quotes and backslashes are backslash-escaped (Schema::literal),
     * and every tuple has one value per column. Nothing may follow but
     * whitespace: no SELECT, subquery, function call, column reference,
     * ON DUPLICATE KEY UPDATE or second clause. Linear, using strcspn/strspn
     * so a multi-MB statement is checked at C speed.
     */
    public static function isDumpedInsert(string $s): bool
    {
        $n = strlen($s);
        $p = strlen(self::INSERT_HEAD);
        if ($n <= $p || strncmp($s, self::INSERT_HEAD, $p) !== 0) {
            return false;
        }
        $cols = 0;
        while (true) {
            $p = self::ident($s, $p, $n);
            if ($p < 0) {
                return false;
            }
            $cols++;
            if ($p < $n && $s[$p] === ',') {
                $p++;
                continue;
            }
            break;
        }
        if (substr($s, $p, strlen(self::VALUES)) !== self::VALUES) {
            return false;
        }
        $p += strlen(self::VALUES);
        while (true) {
            if ($p >= $n || $s[$p] !== '(') {
                return false;
            }
            $p++;
            $vals = 0;
            while (true) {
                $p = self::literal($s, $p, $n);
                if ($p < 0 || $p >= $n) {
                    return false;
                }
                $vals++;
                if ($s[$p] === ',') {
                    $p++;
                    continue;
                }
                if ($s[$p] !== ')') {
                    return false;
                }
                $p++;
                break;
            }
            if ($vals !== $cols) {
                return false;
            }
            if ($p < $n && $s[$p] === ',') {
                $p++;
                continue;
            }
            break;
        }
        if ($p < $n && $s[$p] === ';') {
            $p++;
        }
        return $p + strspn($s, self::WS, $p) === $n;
    }

    /**
     * The same INSERT with the BIT values of an older backup as the numbers they were. Up to version 0.3.2 a BIT was
     * written as the bytes of its digits, 200 as 0x323030; since then it is a number, and never anything in hex. So the
     * form of a value says which it is. Call it only for what isDumpedInsert() accepts.
     *
     * @param string[] $bits the names of the BIT columns
     */
    public static function withBitsAsNumbers(string $s, array $bits): string
    {
        $n = strlen($s);
        $p = strlen(self::INSERT_HEAD);
        $is = [];
        do {
            $end = self::ident($s, $p, $n);
            $is[] = in_array(self::unquote(substr($s, $p, $end - $p)), $bits, true);
            $p = $end + 1;
        } while ($s[$end] === ',');
        if (!in_array(true, $is, true)) {
            return $s;
        }
        $out = '';
        $done = 0;
        $i = 0;
        $p = $end + strlen(self::VALUES) + 1;
        while (true) {
            $end = self::literal($s, $p, $n);
            if ($is[$i] && preg_match('/\G0x((?:3[0-9])++)(?=[,)])/A', $s, $m, 0, $p) === 1) {
                $out .= substr($s, $done, $p - $done) . hex2bin($m[1]);
                $done = $end;
            }
            if ($s[$end] === ',') {
                $i++;
                $p = $end + 1;
                continue;
            }
            if (($s[$end + 1] ?? '') !== ',') {
                return $out . substr($s, $done);
            }
            $i = 0;
            $p = $end + 3;
        }
    }

    /** A backquoted name, and one or more of them with commas between. Possessive, so a long list needs no backtracking. */
    private const NAME = '`(?:[^`]++|``)++`';
    private const NAMES = self::NAME . '(?:\s*+,\s*+' . self::NAME . ')*+';

    private const VIEW_RE = '/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\s+(' . self::NAME . ')\s+(?:\(\s*'
        . self::NAMES . '\s*\)\s+)?AS\s/i';

    /**
     * The name a dumped view definition creates: `CREATE [OR REPLACE]
     * [ALGORITHM=x] [SQL SECURITY x] VIEW `name` [(cols)] AS ...` as SHOW CREATE
     * VIEW prints it (the DEFINER is stripped by the dumper). Null for any
     * other shape, an unquoted or database-qualified name included, so the
     * importer can hold the archive to the one view its manifest names.
     */
    public static function dumpedViewName(string $sql): ?string
    {
        return preg_match(self::VIEW_RE, $sql, $m) === 1 ? self::unquote($m[1]) : null;
    }

    /** What a dumped view definition selects, everything after its AS; null for any shape dumpedViewName() refuses. */
    public static function dumpedViewSelect(string $sql): ?string
    {
        return preg_match(self::VIEW_RE, $sql, $m) === 1 ? substr($sql, strlen($m[0])) : null;
    }

    /**
     * The same view without the name of its database in front of tables and functions. A text and a column of that name
     * stay. Everything stays when a table in the view goes by that name: in front of a column it means that table then.
     */
    public static function withoutDatabase(string $sql, string $database): string
    {
        $name = ['i', '`' . str_replace('`', '``', $database) . '`'];
        $toks = self::lex($sql, $at, false) ?? [];
        $out = '';
        $done = 0;
        foreach ($toks as $i => $tok) {
            $before = $toks[$i - 1] ?? null;
            if ($tok !== $name || $before === ['p', '.'] || $before === ['w', 'AS']) {
                continue;
            }
            if (($toks[$i + 1] ?? null) !== ['p', '.']) {
                return $sql;
            }
            $out .= substr($sql, $done, $at[$i] - $done);
            $done = $at[$i + 1] + 1;
        }
        return $out . substr($sql, $done);
    }

    /** The name a backquoted identifier stands for. */
    public static function unquote(string $ident): string
    {
        return str_replace('``', '`', substr($ident, 1, -1));
    }

    /** A backquoted identifier starting at $p (`` escapes a backquote); the offset after it, or -1. */
    private static function ident(string $s, int $p, int $n): int
    {
        if ($p >= $n || $s[$p] !== '`') {
            return -1;
        }
        $start = ++$p;
        while (true) {
            $p += strcspn($s, '`', $p);
            if ($p >= $n) {
                return -1;
            }
            if ($p + 1 < $n && $s[$p + 1] === '`') {
                $p += 2;
                continue;
            }
            return $p === $start ? -1 : $p + 1;
        }
    }

    /** One Schema::literal() value starting at $p; the offset after it, or -1. */
    private static function literal(string $s, int $p, int $n): int
    {
        if ($p >= $n) {
            return -1;
        }
        $c = $s[$p];
        if ($c === "'") {
            $p++;
            while (true) {
                $p += strcspn($s, "'\\", $p);
                if ($p >= $n) {
                    return -1;
                }
                if ($s[$p] === "'") {
                    return $p + 1;
                }
                if ($p + 1 >= $n) {
                    return -1;
                }
                $p += 2;
            }
        }
        if ($c === 'N') {
            return substr($s, $p, 4) === 'NULL' ? $p + 4 : -1;
        }
        if ($c === '0' && $p + 1 < $n && $s[$p + 1] === 'x') {
            $k = $p + 2 < $n ? strspn($s, self::HEX, $p + 2) : 0;
            return $k > 0 ? $p + 2 + $k : -1;
        }
        if ($c === '-') {
            $p++;
        }
        $k = $p < $n ? strspn($s, self::DIGITS, $p) : 0;
        return $k > 0 ? $p + $k : -1;
    }

    // ---- CREATE TABLE ------------------------------------------------------

    private const TABLE_HEAD = 'CREATE TABLE `' . DbDumper::TABLE_TOKEN . '`';

    /** Words that never belong anywhere in a dumped table definition. */
    private const DENY = ['SELECT' => 1, 'UNION' => 1, 'TABLE' => 1, 'DIRECTORY' => 1, 'LOAD_FILE' => 1, 'SLEEP' => 1, 'BENCHMARK' => 1,
        'CONNECTION' => 1, 'INSERT_METHOD' => 1];

    /** Table options SHOW CREATE TABLE prints (MySQL 5.7/8, MariaDB 10/11), each taking one value. */
    private const OPTIONS = ['ENGINE' => 1, 'AUTO_INCREMENT' => 1, 'AVG_ROW_LENGTH' => 1, 'CHARSET' => 1, 'COLLATE' => 1, 'CHECKSUM' => 1,
        'TABLE_CHECKSUM' => 1, 'COMMENT' => 1, 'COMPRESSION' => 1, 'ENCRYPTION' => 1, 'ENCRYPTED' => 1, 'ENCRYPTION_KEY_ID' => 1,
        'KEY_BLOCK_SIZE' => 1, 'MAX_ROWS' => 1, 'MIN_ROWS' => 1, 'PACK_KEYS' => 1, 'PAGE_CHECKSUM' => 1, 'PAGE_COMPRESSED' => 1,
        'PAGE_COMPRESSION_LEVEL' => 1, 'ROW_FORMAT' => 1, 'STATS_AUTO_RECALC' => 1, 'STATS_PERSISTENT' => 1, 'STATS_SAMPLE_PAGES' => 1,
        'DELAY_KEY_WRITE' => 1, 'TRANSACTIONAL' => 1, 'IETF_QUOTES' => 1, 'SEQUENCE' => 1, 'AUTOEXTEND_SIZE' => 1, 'TABLESPACE' => 1,
        'STORAGE' => 1];

    /** Options MariaDB prints with their name in backquotes, because the engine and not the server knows them. The others of that form can name a file or a server. */
    private const ENGINE_OPTIONS = ['PAGE_COMPRESSED' => 1, 'PAGE_COMPRESSION_LEVEL' => 1, 'ENCRYPTED' => 1, 'ENCRYPTION_KEY_ID' => 1, 'IETF_QUOTES' => 1];

    /** Storage engines a restored table may use; FEDERATED, CONNECT, MERGE and the like reach outside the table and are refused. */
    private const ENGINES = ['INNODB' => 1, 'MYISAM' => 1, 'ARIA' => 1, 'MEMORY' => 1, 'HEAP' => 1, 'ARCHIVE' => 1, 'CSV' => 1,
        'ROCKSDB' => 1, 'TOKUDB' => 1];

    /**
     * True for `CREATE TABLE `<token>` ( <definitions> ) <table options> [PARTITION BY ...]`
     * as SHOW CREATE TABLE prints it. The definition list must be balanced
     * (strings, identifiers and comments are skipped, not counted), and what
     * follows it may only be allowlisted options with one plain value each,
     * then an optional partition clause. Refused anywhere: SELECT, UNION,
     * TABLE, DIRECTORY (DATA/INDEX DIRECTORY), CONNECTION, LIKE as the first
     * definition, `;`, `@`, double quotes. Executable comments (/*!50100 ... *\/)
     * are read as the SQL they are. A foreign key or a sequence passes only in
     * the exact form SHOW CREATE TABLE prints, so splitForeignKeys() and
     * sequences() name every other table the definition reaches.
     */
    public static function isDumpedCreateTable(string $sql): bool
    {
        if (strncmp($sql, self::TABLE_HEAD, strlen(self::TABLE_HEAD)) !== 0) {
            return false;
        }
        $toks = self::lex(substr($sql, strlen(self::TABLE_HEAD)));
        if ($toks === null || $toks === [] || $toks[0] !== ['p', '(']) {
            return false;
        }
        foreach ($toks as [$type, $v]) {
            if (($type === 'w' && isset(self::DENY[$v])) || ($type === 'p' && ($v === ';' || $v === '@'))) {
                return false;
            }
        }
        if (($toks[1] ?? null) === ['w', 'LIKE'] || self::splitForeignKeys($sql) === null || self::sequences($sql) === null) {
            return false;
        }
        $depth = 0;
        $i = 0;
        $n = count($toks);
        for (; $i < $n; $i++) {
            if ($toks[$i][0] !== 'p') {
                continue;
            }
            if ($toks[$i][1] === '(') {
                $depth++;
            } elseif ($toks[$i][1] === ')' && --$depth === 0) {
                break;
            }
        }
        if ($depth !== 0 || $i >= $n || $i === 1) {
            return false;
        }
        for ($i++; $i < $n;) {
            [$type, $v] = $toks[$i];
            if ($type === 'p' && $v === ',') {
                $i++;
                continue;
            }
            if ($type === 'i') {
                $value = $toks[$i + 2][0] ?? 'p';
                if (!isset(self::ENGINE_OPTIONS[strtoupper(self::unquote($v))]) || ($toks[$i + 1] ?? null) !== ['p', '='] || ($value !== 's' && $value !== 'w')) {
                    return false;
                }
                $i += 3;
                continue;
            }
            if ($type !== 'w') {
                return false;
            }
            if ($v === 'WITH') { // the table keeps its history; a backup has the rows of today
                if (($toks[$i + 1] ?? null) !== ['w', 'SYSTEM'] || ($toks[$i + 2] ?? null) !== ['w', 'VERSIONING']) {
                    return false;
                }
                $i += 3;
                continue;
            }
            if ($v === 'PARTITION') {
                return ($toks[$i + 1] ?? null) === ['w', 'BY'] && self::plainPartitions(array_slice($toks, $i + 2));
            }
            $name = $v;
            $i++;
            if ($v === 'DEFAULT') {
                $v = $toks[$i][1] ?? '';
                $i++;
            }
            if ($v === 'CHARACTER') {
                if (($toks[$i] ?? null) !== ['w', 'SET']) {
                    return false;
                }
                $v = 'CHARSET';
                $i++;
            }
            if (!isset(self::OPTIONS[$v]) || ($name === 'DEFAULT' && $v !== 'CHARSET' && $v !== 'COLLATE')) {
                return false;
            }
            if (($toks[$i] ?? null) === ['p', '=']) {
                $i++;
            }
            if (!isset($toks[$i]) || $toks[$i][0] === 'p') {
                return false;
            }
            if ($v === 'ENGINE' && ($toks[$i][0] !== 'w' || !isset(self::ENGINES[$toks[$i][1]]))) {
                return false;
            }
            $i++;
        }
        return true;
    }

    /**
     * Parentheses in the partition clause close in order and end at depth zero, and every engine it names is an
     * allowed one: a table that names no engine itself takes the one of its partitions.
     */
    private static function plainPartitions(array $toks): bool
    {
        $depth = 0;
        foreach ($toks as $i => [$type, $v]) {
            if ($type === 'p' && $v === '(') {
                $depth++;
            } elseif ($type === 'p' && $v === ')' && --$depth < 0) {
                return false;
            } elseif ($type === 'w' && $v === 'ENGINE') {
                // punctuation behind it: MySQL 5.7 prints a column of that name without quotes
                $engine = $toks[$i + (($toks[$i + 1] ?? null) === ['p', '='] ? 2 : 1)] ?? ['', ''];
                if ($engine[0] !== 'p' && ($engine[0] !== 'w' || !isset(self::ENGINES[$engine[1]]))) {
                    return false;
                }
            }
        }
        return $depth === 0;
    }

    /** One foreign key as SHOW CREATE TABLE prints it, from behind the comma before it. */
    private const KEY_RE = '/^\s+CONSTRAINT (' . self::NAME . ') FOREIGN KEY \((' . self::NAMES . ')\) REFERENCES (?:(' . self::NAME . ')\.)?(' . self::NAME . ') \(('
        . self::NAMES . ')\)((?: ON (?:DELETE|UPDATE) (?:RESTRICT|CASCADE|SET NULL|SET DEFAULT|NO ACTION)){0,2})$/D';

    /**
     * The foreign keys of a dumped table definition, and the definition without them, otherwise byte for byte the
     * same. Null when the word REFERENCES or FOREIGN stands in anything but the form SHOW CREATE TABLE prints (a
     * reference inside a column, an unquoted name, a comment in between): the caller refuses such a definition.
     *
     * @return array{0:string,1:list<array{name:string,columns:list<string>,schema:?string,table:string,parents:list<string>,rules:string}>}|null
     */
    public static function splitForeignKeys(string $sql): ?array
    {
        $head = strlen(self::TABLE_HEAD);
        $toks = self::lex(substr($sql, $head), $at);
        if ($toks === null) {
            return null;
        }
        $names = function (string $list): array {
            preg_match_all('/' . self::NAME . '/', $list, $m);
            return array_map([self::class, 'unquote'], $m[0]);
        };
        $keys = [];
        $rest = '';
        $done = 0;
        $depth = 0;
        $comma = null; // where the comma before the current definition is; none before the first one
        $found = false;
        $inList = true;
        foreach ($toks as $i => [$type, $v]) {
            if ($type === 'w' && ($v === 'REFERENCES' || $v === 'FOREIGN')) {
                $found = true;
            }
            if ($type !== 'p') {
                continue;
            }
            if ($v === '(') {
                $depth++;
            } elseif ($depth === 1 && ($v === ',' || $v === ')')) {
                $end = $head + $at[$i];
                if ($found) {
                    $text = $inList && $comma !== null ? rtrim(substr($sql, $comma + 1, $end - $comma - 1), self::WS) : '';
                    if (preg_match(self::KEY_RE, $text, $m) !== 1) {
                        return null;
                    }
                    $keys[] = ['name' => self::unquote($m[1]), 'columns' => $names($m[2]), 'schema' => $m[3] === '' ? null : self::unquote($m[3]),
                        'table' => self::unquote($m[4]), 'parents' => $names($m[5]), 'rules' => $m[6]];
                    $rest .= substr($sql, $done, $comma - $done);
                    $done = $comma + 1 + strlen($text);
                    $found = false;
                }
                $comma = $end;
            }
            if ($v === ')' && --$depth === 0) {
                $inList = false;
            }
        }
        return $found ? null : [$rest . substr($sql, $done), $keys];
    }

    /**
     * [database, name] of every sequence the column defaults of a dumped table definition draw from, which MariaDB
     * prints as nextval(`db`.`seq`). Null when a sequence is reached in any other way; setval() would even write to it.
     *
     * @return list<array{0:string,1:string}>|null
     */
    public static function sequences(string $sql): ?array
    {
        $toks = self::lex(substr($sql, strlen(self::TABLE_HEAD)));
        $out = [];
        foreach ($toks ?? [] as $i => [$type, $v]) {
            $next = $toks[$i + 1] ?? null;
            if ($type !== 'w') {
                continue;
            }
            if (($v === 'NEXT' || $v === 'PREVIOUS') && $next === ['w', 'VALUE']) {
                return null;
            }
            if (($v === 'NEXTVAL' || $v === 'LASTVAL' || $v === 'SETVAL') && $next === ['p', '(']) {
                $args = array_slice($toks, $i + 2, 4);
                if ($v === 'SETVAL' || array_column($args, 0) !== ['i', 'p', 'i', 'p'] || $args[1][1] !== '.' || $args[3][1] !== ')') {
                    return null;
                }
                $out[] = [self::unquote($args[0][1]), self::unquote($args[2][1])];
            }
        }
        return $toks === null ? null : $out;
    }

    /** The same table definition with its checks unnamed, so the server names them after the table. */
    public static function withoutCheckNames(string $sql): string
    {
        $toks = self::lex($sql, $at) ?? [];
        for ($i = count($toks) - 3; $i >= 0; $i--) {
            if ($toks[$i] === ['w', 'CONSTRAINT'] && $toks[$i + 1][0] === 'i' && $toks[$i + 2] === ['w', 'CHECK']) {
                $sql = substr_replace($sql, '', $at[$i], $at[$i + 2] - $at[$i]);
            }
        }
        return $sql;
    }

    /**
     * Whether a server that takes the statement for latin1 can see a space where lex() sees a letter: the byte A0
     * outside quotes. True as well for what lex() cannot read.
     */
    public static function hasLatin1Space(string $sql): bool
    {
        $toks = self::lex($sql);
        foreach ($toks ?? [] as [$type, $v]) {
            if ($type === 'w' && strpos($v, "\xa0") !== false) {
                return true;
            }
        }
        return $toks === null;
    }

    /** A fraction or a number with an exponent that runs into a word. The server reads two tokens, but 2nd_id is one name. */
    private const NUMBER_THEN_WORD = '/\G(?:\d++[eE][+-]?\d++|\d*+\.\d++(?:[eE][+-]?\d++)?+|\d++\.(?:[eE][+-]?\d++)?+)[A-Za-z_$\x80-\xff]/A';

    /**
     * The index hints MySQL 8 prints behind the word select. A server that does not know them looks for the first end of
     * a comment, so no name in them may hold one.
     */
    private const HINT_NAME = '`(?:(?!\*\/)[^`]|``)++`';
    private const HINTS = '/\G\/\*\+ (?:[A-Z_]++\(' . self::HINT_NAME . '@' . self::HINT_NAME . '(?: ' . self::HINT_NAME . '(?:, ' . self::HINT_NAME . ')*+)?\) )++\*\//A';

    /**
     * Tokens of a DDL fragment: ['w', UPPERCASED word], ['s', string], ['i', identifier], ['p', one punctuation byte].
     * Null when it holds anything MySQL could read differently: a double quote,
     * an unterminated string, identifier or comment, a nested executable comment,
     * a number that runs into a word, a backslash or a control character.
     * $at receives the offset of each token. With $comments off any comment is
     * refused too: a view as the server prints it has none but index hints.
     *
     * @return list<array{0:string,1:string}>|null
     */
    public static function lex(string $s, ?array &$at = null, bool $comments = true): ?array
    {
        $n = strlen($s);
        $out = [];
        $at = [];
        $exec = false;
        $execEnd = -1;
        $p = 0;
        while (true) {
            $p += strspn($s, self::WS . "\f\v", $p);
            if ($p >= $n) {
                break;
            }
            $c = $s[$p];
            $next = $p + 1 < $n ? $s[$p + 1] : '';
            $start = $p;
            if ($c === "'") {
                $p++;
                while (true) {
                    $p += strcspn($s, "'\\", $p);
                    if ($p >= $n) {
                        return null;
                    }
                    if ($s[$p] === '\\') {
                        if ($p + 1 >= $n) {
                            return null;
                        }
                        $p += 2;
                        continue;
                    }
                    if ($p + 1 < $n && $s[$p + 1] === "'") {
                        $p += 2;
                        continue;
                    }
                    $p++;
                    break;
                }
                $out[] = ['s', substr($s, $start, $p - $start)];
            } elseif ($c === '`') {
                $end = self::ident($s, $p, $n);
                if ($end < 0) {
                    return null;
                }
                $out[] = ['i', substr($s, $p, $end - $p)];
                $p = $end;
            } elseif ($c === '"') {
                return null;
            } elseif (!$comments && (($c === '/' && $next === '*') || $c === '#' || ($c === '-' && $next === '-'))) {
                if (end($out) !== ['w', 'SELECT'] || preg_match(self::HINTS, $s, $m, 0, $p) !== 1) {
                    return null;
                }
                $p += strlen($m[0]);
            } elseif ($c === '/' && $next === '*') {
                if (preg_match('/\G\/\*M?!(\d*)(\s?)/A', $s, $m, 0, $p) === 1) {
                    // a version is 5 or 6 digits and a space, any other digits are text the server runs
                    if ($exec || ($m[1] !== '' && ($m[2] === '' || strlen($m[1]) < 5 || strlen($m[1]) > 6))) {
                        return null;
                    }
                    // MySQL skips a /*!NNNNN comment newer than the server, and
                    // MySQL reads /*M! as a plain comment, both up to the first
                    // */ whatever quotes come before it; MariaDB runs both. The
                    // close this lexer finds must be that same first */, so the
                    // two readings agree on where the comment ends.
                    $exec = true;
                    $execEnd = (int) strpos($s, '*/', $p);
                    $p += strlen($m[0]);
                } else {
                    $end = strpos($s, '*/', $p + 2);
                    if ($end === false) {
                        return null;
                    }
                    $p = $end + 2;
                }
            } elseif ($c === '*' && $next === '/') {
                if (!$exec || $p !== $execEnd) {
                    return null;
                }
                $exec = false;
                $p += 2;
            } elseif ($c === '#' || ($c === '-' && $next === '-' && ($p + 2 >= $n || ord($s[$p + 2]) <= 32))) {
                $end = strpos($s, "\n", $p);
                $p = $end === false ? $n : $end + 1;
            } elseif (preg_match(self::NUMBER_THEN_WORD, $s, $m, 0, $p) !== 0) {
                return null;
            } elseif (preg_match('/\G[A-Za-z0-9_$\x80-\xff]+/A', $s, $m, 0, $p) === 1) {
                $out[] = ['w', strtoupper($m[0])];
                $p += strlen($m[0]);
            } elseif ($c === '\\' || $c === "\x7f" || ord($c) < 32) {
                return null; // \N is NULL for some servers, and a control character behind -- makes a comment
            } else {
                $out[] = ['p', $c];
                $p++;
            }
            if (count($out) > count($at)) {
                $at[] = $start;
            }
        }
        return $exec ? null : $out;
    }
}
