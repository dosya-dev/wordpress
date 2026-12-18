<?php
namespace Dosya\Backup\Db;

/**
 * The exact shapes of the statements DbDumper writes, checked before a restore
 * runs them. A backup archive is untrusted input: a prefix check alone let
 * `INSERT INTO <token> SELECT ... FROM wp_users` or `CREATE TABLE <token> (...)
 * AS SELECT ...` through (report ct_t2yf, 2026-12-13).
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
     * The name a dumped view definition creates: `CREATE [OR REPLACE]
     * [ALGORITHM=x] [SQL SECURITY x] VIEW `name` [(cols)] AS ...` as SHOW CREATE
     * VIEW prints it (the DEFINER is stripped by the dumper). Null for any
     * other shape, an unquoted or database-qualified name included, so the
     * importer can hold the archive to the one view its manifest names
     * (report ct_9EQcP49JuaICozePG1Rkp).
     */
    public static function dumpedViewName(string $sql): ?string
    {
        $re = '/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\s+`((?:[^`]|``)+)`\s+(?:\([^)]*\)\s+)?AS\s/i';
        if (preg_match($re, $sql, $m) !== 1) {
            return null;
        }
        return str_replace('``', '`', $m[1]);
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
     * are read as the SQL they are.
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
        if (($toks[1] ?? null) === ['w', 'LIKE']) {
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
            if ($type !== 'w') {
                return false;
            }
            if ($v === 'PARTITION') {
                return ($toks[$i + 1] ?? null) === ['w', 'BY'] && self::balanced(array_slice($toks, $i + 2));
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

    /** Parentheses in the token list close in order and end at depth zero. */
    private static function balanced(array $toks): bool
    {
        $depth = 0;
        foreach ($toks as [$type, $v]) {
            if ($type === 'p' && $v === '(') {
                $depth++;
            } elseif ($type === 'p' && $v === ')' && --$depth < 0) {
                return false;
            }
        }
        return $depth === 0;
    }

    /**
     * Tokens of a DDL fragment: ['w', UPPERCASED word], ['s', string], ['i', identifier], ['p', one punctuation byte].
     * Null when it holds anything MySQL could read differently: a double quote,
     * an unterminated string, identifier or comment, a nested executable comment.
     *
     * @return list<array{0:string,1:string}>|null
     */
    private static function lex(string $s): ?array
    {
        $n = strlen($s);
        $out = [];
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
            if ($c === "'") {
                $start = $p;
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
            } elseif ($c === '/' && $next === '*') {
                if (preg_match('/\G\/\*(M?!)(\d*)/A', $s, $m, 0, $p) === 1) {
                    if ($exec) {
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
            } elseif (preg_match('/\G[A-Za-z0-9_$\x80-\xff]+/A', $s, $m, 0, $p) === 1) {
                $out[] = ['w', strtoupper($m[0])];
                $p += strlen($m[0]);
            } else {
                $out[] = ['p', $c];
                $p++;
            }
        }
        return $exec ? null : $out;
    }
}
