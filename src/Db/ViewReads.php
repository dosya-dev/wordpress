<?php
namespace Dosya\Backup\Db;

/**
 * The tables and stored functions a dumped view definition reads. A view is SQL from the backup file that the server
 * runs with the rights of the database user, so it could read every table that user can. This follows the select the
 * way SHOW CREATE VIEW prints it, clause by clause, and answers null ("not sure") at the first thing it does not know:
 * the importer then leaves the view out. Same session assumptions as DumpGrammar.
 */
final class ViewReads
{
    /** Words that reach past the tables of a select (files, sequences, table statements) or hold the server up. */
    private const DENY = ['TABLE' => 1, 'INTO' => 1, 'OUTFILE' => 1, 'DUMPFILE' => 1, 'PROCEDURE' => 1, 'LOAD_FILE' => 1,
        'NEXTVAL' => 1, 'LASTVAL' => 1, 'SETVAL' => 1, 'NEXT' => 1, 'PREVIOUS' => 1,
        'SLEEP' => 1, 'BENCHMARK' => 1, 'GET_LOCK' => 1, 'RELEASE_LOCK' => 1, 'RELEASE_ALL_LOCKS' => 1, 'MASTER_POS_WAIT' => 1,
        'SOURCE_POS_WAIT' => 1, 'MASTER_GTID_WAIT' => 1, 'WAIT_FOR_EXECUTED_GTID_SET' => 1, 'WAIT_UNTIL_SQL_THREAD_AFTER_GTIDS' => 1];

    /** The only built-in functions whose arguments may hold a FROM that names no table. */
    private const FROM_CALLS = ['EXTRACT' => 1, 'TRIM' => 1, 'SUBSTRING' => 1, 'SUBSTR' => 1];

    private const SETS = ['UNION' => 1, 'EXCEPT' => 1, 'INTERSECT' => 1];
    private const CLAUSES = ['WHERE' => 1, 'GROUP' => 1, 'HAVING' => 1, 'ORDER' => 1, 'LIMIT' => 1, 'WINDOW' => 1];
    private const JOINS = ['JOIN' => 1, 'STRAIGHT_JOIN' => 1];
    private const SIDES = ['LEFT' => 1, 'RIGHT' => 1, 'INNER' => 1, 'CROSS' => 1, 'OUTER' => 1, 'NATURAL' => 1];

    /** MariaDB keeps the lock a select asks for. These are the last words of that select. */
    private const LOCKS = ['FOR' => 1, 'LOCK' => 1];
    private const LOCK_RE = '/^(?:FOR UPDATE|LOCK IN SHARE MODE)(?: SKIP LOCKED)?(?= |$)/D';

    /** Words that start a part of a select. Met where that part cannot start, the text is not what we think it is. */
    private const PARTS = self::SETS + self::JOINS + ['SELECT' => 1, 'FROM' => 1, 'WHERE' => 1, 'HAVING' => 1, 'WINDOW' => 1, 'WITH' => 1,
        'ON' => 1, 'FOR' => 1, 'LATERAL' => 1];

    /** Two of them start nothing inside json_table() and json_value(), when this word follows. */
    private const JSON_PARTS = ['FOR ORDINALITY' => 1, 'ON EMPTY' => 1, 'ON ERROR' => 1];

    /** Where a select, or a pair of parentheses, may end. */
    private const ENDS = ['select' => 1, 'named' => 1, 'joined' => 1, 'on' => 1, 'tail' => 1, 'locked' => 1, 'closed' => 1, 'expr' => 1, 'call' => 1, 'names' => 1];

    /**
     * Names in the order they appear, a table or function of another database as "database.name". A table name can
     * also be one of `with` (lower case), the queries the view names for itself. A query may be called "database.name"
     * too. It is not in `with` when the view reads that table as well, so nobody takes the table for the query.
     *
     * @return array{tables:list<string>,functions:list<string>,with:list<string>}|null
     */
    public static function of(string $sql): ?array
    {
        $select = DumpGrammar::dumpedViewSelect($sql);
        $toks = $select === null ? null : DumpGrammar::lex($select, $at, false);
        if ($toks === null) {
            return null;
        }
        $out = ['tables' => [], 'functions' => [], 'with' => []];
        $elsewhere = []; // the tables of other databases, lower case
        $n = count($toks);
        $none = ['', ''];
        $stack = [];       // what waits outside the parentheses we are in: [state after them, $group]
        $state = 'query';
        $group = false;    // in parentheses that hold joined tables, not a select
        for ($i = 0; $i < $n; $i++) {
            [$type, $v] = $toks[$i];
            $next = $toks[$i + 1] ?? $none;
            $word = $type === 'w' ? $v : '';
            $open = $type === 'p' && $v === '(';
            $comma = $type === 'p' && $v === ',';
            // without a name behind it WINDOW starts no clause: a server without window functions takes it for an alias
            if ($state !== 'with' && (isset(self::DENY[$word]) || ($word === 'WINDOW' && $next[0] !== 'i'))) {
                return null;
            }
            if ($word === 'GROUP' && ($toks[$i - 1] ?? $none) === ['w', 'WITHIN']) {
                continue; // percentile_cont(0.5) within group (order by ...) is a function, not a clause
            }
            if ($type === 'p' && $v === ')') {
                $derived = $group && $state === 'derived'; // ((select ...)) alias
                if (!$stack || (!$derived && !isset(self::ENDS[$state]))) {
                    return null;
                }
                [$state, $group] = array_pop($stack);
                $state = $derived ? 'derived' : $state;
                continue;
            }
            switch ($state) {
                case 'query':
                    if ($word === 'WITH') {
                        $state = 'with';
                        continue 2;
                    }
                    // no break
                case 'start':
                    if ($open) {
                        $stack[] = ['closed', $group];
                        [$state, $group] = ['start', false];
                    } elseif (self::isSelect($toks, $i)) {
                        $state = 'select';
                    } else {
                        return null;
                    }
                    continue 2;
                case 'closed':
                    if (isset(self::SETS[$word])) {
                        $i += $next === ['w', 'ALL'] || $next === ['w', 'DISTINCT'] ? 1 : 0;
                        $state = 'start';
                    } elseif (isset(self::CLAUSES[$word])) {
                        $state = 'tail';
                    } else {
                        return null;
                    }
                    continue 2;
                case 'locked':
                    if ($word !== 'WITH') {
                        return null;
                    }
                    break;

                // WITH name [(columns)] AS (select), ...
                case 'with':
                    if ($word === 'RECURSIVE') {
                        continue 2;
                    }
                    if ($type !== 'i' && $type !== 'w') {
                        return null;
                    }
                    $out['with'][] = strtolower($type === 'i' ? DumpGrammar::unquote($v) : $v);
                    $state = 'cte';
                    continue 2;
                case 'cte':
                    if ($open) {
                        $stack[] = ['cte', $group];
                        $state = 'names';
                    } elseif ($word === 'AS' && $next === ['p', '(']) {
                        $i++;
                        $stack[] = ['more', $group];
                        [$state, $group] = ['query', false];
                    } else {
                        return null;
                    }
                    continue 2;
                case 'more':
                    if ($comma) {
                        $state = 'with';
                    } elseif (self::isSelect($toks, $i)) {
                        $state = 'select';
                    } elseif ($open) {
                        $stack[] = ['closed', $group];
                        [$state, $group] = ['start', false];
                    } else {
                        return null;
                    }
                    continue 2;

                // the tables behind FROM, JOIN and the commas between them
                case 'from':
                    if ($word === 'DUAL') {
                        $state = 'closed';
                        continue 2;
                    }
                    // no break
                case 'table':
                    if ($type === 'i') {
                        $name = DumpGrammar::unquote($v);
                        if ($next === ['p', '.']) {
                            $i += 2;
                            if (($toks[$i][0] ?? '') !== 'i') {
                                return null;
                            }
                            $name .= '.' . DumpGrammar::unquote($toks[$i][1]);
                            $elsewhere[] = strtolower($name);
                        }
                        $out['tables'][] = $name;
                        $state = 'named';
                    } elseif (($word === 'LATERAL' || $word === 'JSON_TABLE') && $next === ['p', '(']) {
                        $i++;
                        $stack[] = ['derived', $group];
                        // json_table() makes its rows out of an expression, which can hold a query like any other
                        [$state, $group] = [$word === 'LATERAL' ? 'query' : 'expr', false];
                    } elseif ($open) {
                        $derived = $next === ['w', 'WITH'] || self::isSelect($toks, $i + 1);
                        $stack[] = [$derived ? 'derived' : 'joined', $group];
                        [$state, $group] = $derived ? ['query', false] : ['table', true];
                    } else {
                        return null;
                    }
                    continue 2;
                case 'derived':
                    if ($type === 'i') {
                        $state = 'joined';
                        if ($next === ['p', '(']) {
                            $i++;
                            $stack[] = [$state, $group];
                            $state = 'names';
                        }
                    } elseif ($group && (isset(self::SETS[$word]) || isset(self::CLAUSES[$word]))) {
                        // ((select ...) union ...) alias: these parentheses hold a query after all, MySQL 5.7 prints a union so
                        $stack[count($stack) - 1][0] = 'derived';
                        [$state, $group] = ['closed', false];
                        $i--;
                    } elseif ($word !== 'AS') {
                        return null;
                    }
                    continue 2;
                case 'named':
                    if ($type === 'i') {
                        $state = 'joined';
                        continue 2;
                    }
                    if ($word === 'AS' && $next[0] === 'i') {
                        continue 2;
                    }
                    if ($word === 'PARTITION' && $next === ['p', '(']) {
                        $i++;
                        $stack[] = [$state, $group];
                        $state = 'names';
                        continue 2;
                    }
                    // no break
                case 'joined':
                    if ($word === 'USE' || $word === 'FORCE' || $word === 'IGNORE') {
                        $state = 'hint';
                        continue 2;
                    }
                    if (!$comma && !isset(self::JOINS[$word]) && !isset(self::SIDES[$word]) && !isset(self::SETS[$word]) && !isset(self::CLAUSES[$word])
                        && !isset(self::LOCKS[$word]) && $word !== 'ON' && $word !== 'USING' && $word !== 'WITH') {
                        return null;
                    }
                    break;
                case 'joining':
                    if (isset(self::JOINS[$word])) {
                        $state = 'table';
                    } elseif (!isset(self::SIDES[$word])) {
                        return null;
                    }
                    continue 2;
                case 'hint':
                    if ($open) {
                        $stack[] = ['joined', $group];
                        $state = 'names';
                    } elseif (!in_array($word, ['INDEX', 'KEY', 'FOR', 'JOIN', 'ORDER', 'GROUP', 'BY'], true)) {
                        return null;
                    }
                    continue 2;
                case 'names':
                    if (($type !== 'i' && $type !== 'w' && !$comma) || isset(self::PARTS[$word])) {
                        return null;
                    }
                    continue 2;
            }

            if ($state === 'expr' && isset(self::SETS[$word])) {
                $state = 'closed'; // the same in an expression: exists((select ...) union ...)
                $i--;
                continue;
            }

            // what ends an expression: the next table or the next clause
            if ($state === 'select' && $word === 'FROM') {
                $state = 'from';
                continue;
            }
            if ($state === 'select' && $word === 'STRAIGHT_JOIN') {
                continue;
            }
            if ($state === 'joined' || $state === 'named' || $state === 'on') {
                if ($comma || isset(self::JOINS[$word])) {
                    $state = 'table';
                    continue;
                }
                if (isset(self::SIDES[$word]) && $next !== ['p', '(']) {
                    $state = 'joining';
                    continue;
                }
                if ($word === 'ON') {
                    $state = 'on';
                    continue;
                }
                if ($word === 'USING' && $next === ['p', '(']) {
                    $i++;
                    $stack[] = ['joined', $group];
                    $state = 'names';
                    continue;
                }
            }
            if ($state !== 'expr' && $state !== 'call' && (isset(self::SETS[$word]) || isset(self::CLAUSES[$word]) || isset(self::LOCKS[$word]) || $word === 'WITH')) {
                if ($group) {
                    return null;
                }
                if (isset(self::SETS[$word])) {
                    $i += $next === ['w', 'ALL'] || $next === ['w', 'DISTINCT'] ? 1 : 0;
                    $state = 'start';
                } elseif (isset(self::CLAUSES[$word])) {
                    $state = 'tail';
                } elseif (preg_match(self::LOCK_RE, implode(' ', array_column(array_slice($toks, $i, 6), 1)), $m) === 1) {
                    $i += substr_count($m[0], ' ');
                    $state = 'locked';
                } elseif ($state === 'tail' && ($next === ['w', 'ROLLUP'] || $next === ['w', 'TIES'])) {
                    $i++;
                } elseif (!$stack && preg_match('/^(CASCADED |LOCAL )?CHECK OPTION$/D', implode(' ', array_column(array_slice($toks, $i + 1, 4), 1))) === 1) {
                    return $out;
                } else {
                    return null;
                }
                continue;
            }

            // the expression itself
            if (!isset(self::ENDS[$state]) || $state === 'joined' || $state === 'named') {
                return null;
            }
            if ($type === 'i') {
                $name = DumpGrammar::unquote($v);
                while (($toks[$i + 1] ?? $none) === ['p', '.']) {
                    $i += 2;
                    if (($toks[$i][0] ?? '') !== 'i') {
                        return null;
                    }
                    $name .= '.' . DumpGrammar::unquote($toks[$i][1]);
                }
                if (($toks[$i + 1] ?? $none) === ['p', '(']) {
                    $out['functions'][] = $name;
                }
            } elseif ($open) {
                $before = $toks[$i - 1] ?? $none;
                $stack[] = [$state, $group];
                $group = false;
                $state = $next === ['w', 'SELECT'] || $next === ['w', 'WITH'] ? 'query'
                    : ($before[0] === 'w' && isset(self::FROM_CALLS[$before[1]]) ? 'call' : 'expr');
            } elseif ($type === 'p' && $v === '.') {
                // between the digits of a number, never between names: those are read as a whole above
                if (preg_match('/^\d+$/D', $toks[$i - 1][1] ?? '') !== 1 || $next[0] !== 'w' || preg_match('/^\d/', $next[1]) !== 1) {
                    return null;
                }
            } elseif ($type === 'p' && strpos(',+-*/%=<>!&|^~', $v) === false) {
                return null;
            } elseif (isset(self::PARTS[$word]) && !($state === 'call' && ($word === 'FROM' || $word === 'FOR')) && !($word === 'WITH' && $next === ['w', 'QUERY'])
                && !($state === 'expr' && isset(self::JSON_PARTS[$word . ' ' . $next[1]]))) {
                return null;
            }
        }
        $out['with'] = array_values(array_diff($out['with'], $elsewhere));
        return $stack || !isset(self::ENDS[$state]) ? null : $out;
    }

    /** Whether a select starts at $i, or what can stand in its place: rows, as values (1),(2) in MariaDB and values row(1),row(2) in MySQL. */
    private static function isSelect(array $toks, int $i): bool
    {
        $word = $toks[$i] ?? null;
        $next = $toks[$i + 1] ?? null;
        return $word === ['w', 'SELECT'] || ($word === ['w', 'VALUES'] && ($next === ['p', '('] || $next === ['w', 'ROW']));
    }
}
