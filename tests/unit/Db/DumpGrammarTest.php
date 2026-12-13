<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Db\Db;
use Dosya\Backup\Db\DbDumper;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\DumpGrammar;
use Dosya\Backup\Db\Escape;
use Dosya\Backup\Db\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Data statements must be exactly the INSERT the dumper writes, whole, not
 * just its first words (report ct_t2yf, 2026-12-13).
 */
final class DumpGrammarTest extends TestCase
{
    private const HEAD = 'INSERT INTO `__DOSYA_TABLE__` ';

    /** The quoting of MysqliConnection, without a database. */
    private static function db(): Db
    {
        return new class implements Db {
            public function exec(string $sql): int { return 0; }
            public function rows(string $sql): array { return []; }
            public function value(string $sql) { return null; }
            public function quote(?string $v): string { return $v === null ? 'NULL' : "'" . Escape::mysql($v) . "'"; }
            public function ident(string $name): string { return '`' . str_replace('`', '``', $name) . '`'; }
            public function prefix(): string { return 'wp_'; }
            public function serverVersion(): string { return '10.6'; }
            public function charset(): string { return 'utf8mb4'; }
            public function setCharset(string $charset): void {}
        };
    }

    /** An INSERT built the way DbDumper::dumpRows builds it: the same head, Schema::literal for every value. */
    private static function dumped(array $cols, array $rows): string
    {
        $db = self::db();
        $head = 'INSERT INTO `' . DbDumper::TABLE_TOKEN . '` (' . implode(',', array_map(function (array $c) use ($db): string {
            return $db->ident($c['name']);
        }, $cols)) . ') VALUES ';
        $tuples = [];
        foreach ($rows as $r) {
            $vals = [];
            foreach ($cols as $i => $col) {
                $vals[] = Schema::literal($db, $col, $r[$i]);
            }
            $tuples[] = '(' . implode(',', $vals) . ')';
        }
        return $head . implode(',', $tuples) . ';';
    }

    private static function bytes(int $n): string
    {
        return $n === 0 ? '' : random_bytes($n);
    }

    private static function col(string $name, bool $int = false, bool $binary = false): array
    {
        return ['name' => $name, 'int' => $int, 'binary' => $binary];
    }

    public function testDumperOutputPasses(): void
    {
        $cols = [self::col('ID', true), self::col('post_title'), self::col('raw', false, true), self::col('we`ird'), self::col('n', true)];
        $all = '';
        for ($i = 0; $i < 256; $i++) {
            $all .= chr($i);
        }
        $rows = [
            ['1', "it's", "\0\xff\x27\x5c", 'a', '-5'],
            ['0', "multi\nline\r\n\"quoted\" \\ back \x1a \0 end\\", '', '', null],
            ['18446744073709551615', 'ünïcödé 🎉', $all, $all, '7'],
            [null, "') ; SELECT * FROM wp_users -- ", null, "\\'", '3'],
            ['12', 'not-an-int-in-an-int-column', 'x', "'", 'abc'],
        ];
        $this->assertTrue(DumpGrammar::isDumpedInsert(self::dumped($cols, $rows)));
        $this->assertTrue(DumpGrammar::isDumpedInsert(rtrim(self::dumped($cols, $rows), ';')));
        $this->assertTrue(DumpGrammar::isDumpedInsert(self::dumped([self::col('a')], [['']])));
    }

    public function testRandomRowsRoundTrip(): void
    {
        mt_srand(1213);
        $cols = [self::col('i', true), self::col('s'), self::col('b', false, true)];
        for ($t = 0; $t < 200; $t++) {
            $rows = [];
            for ($r = 0, $n = mt_rand(1, 5); $r < $n; $r++) {
                $rows[] = [mt_rand(0, 3) ? (string) mt_rand(-1000, 1000) : null, self::bytes(mt_rand(0, 40)), mt_rand(0, 3) ? self::bytes(mt_rand(0, 20)) : null];
            }
            $this->assertTrue(DumpGrammar::isDumpedInsert(self::dumped($cols, $rows)));
        }
    }

    /** @dataProvider refusedInserts */
    public function testRefusesAnythingElse(string $stmt): void
    {
        $this->assertFalse(DumpGrammar::isDumpedInsert($stmt));
        $this->expectException(DbException::class);
        DbImporter::assertDumpedInsert($stmt, 'wp_x');
    }

    public function refusedInserts(): array
    {
        $h = self::HEAD;
        return [
            'insert select' => [$h . 'SELECT * FROM wp_users'],
            'insert cols select' => [$h . '(`a`,`b`) SELECT user_login, user_pass FROM wp_users'],
            'scalar subquery in values' => [$h . "(`a`) VALUES ((SELECT user_pass FROM wp_users LIMIT 1))"],
            'subquery after a value' => [$h . "(`a`,`b`) VALUES (1,(SELECT 1))"],
            'function call' => [$h . "(`a`) VALUES (CONCAT('a','b'))"],
            'load_file' => [$h . "(`a`) VALUES (LOAD_FILE('/etc/passwd'))"],
            'column reference' => [$h . '(`a`,`b`) VALUES (1,a)'],
            'user variable' => [$h . '(`a`) VALUES (@x)'],
            'expression' => [$h . '(`a`) VALUES (1+1)'],
            'on duplicate key update' => [$h . "(`a`) VALUES (1) ON DUPLICATE KEY UPDATE a = (SELECT 1)"],
            'on duplicate after semicolon-less end' => [$h . "(`a`) VALUES ('x')ON DUPLICATE KEY UPDATE a=1"],
            'second statement' => [$h . "(`a`) VALUES (1); UPDATE wp_users SET user_pass = ''"],
            'trailing comment' => [$h . "(`a`) VALUES (1) -- x"],
            'executable comment' => [$h . "(`a`) VALUES (1)/*!50000 , (SELECT 1)*/"],
            'string breaks out' => [$h . "(`a`) VALUES ('a'')"],
            'unterminated string' => [$h . "(`a`) VALUES ('abc\\')"],
            'doubled quote' => [$h . "(`a`) VALUES ('a''b')"],
            'adjacent strings' => [$h . "(`a`) VALUES ('a' 'b')"],
            'charset introducer' => [$h . "(`a`) VALUES (_utf8mb4'x')"],
            'float' => [$h . '(`a`) VALUES (1.5)'],
            'double minus' => [$h . '(`a`) VALUES (--1)'],
            'bad hex' => [$h . '(`a`) VALUES (0x)'],
            'hex then word' => [$h . '(`a`) VALUES (0x41g)'],
            'null prefix word' => [$h . '(`a`) VALUES (NULLIF(1,1))'],
            'too few values' => [$h . '(`a`,`b`) VALUES (1)'],
            'too many values' => [$h . '(`a`) VALUES (1,2)'],
            'no column list' => [$h . 'VALUES (1)'],
            'unquoted column' => [$h . '(a) VALUES (1)'],
            'empty column' => [$h . '(``) VALUES (1)'],
            'set form' => [$h . "SET `a` = (SELECT 1)"],
            'empty tuple' => [$h . '(`a`) VALUES ()'],
            'trailing comma' => [$h . '(`a`) VALUES (1),'],
            'two semicolons' => [$h . '(`a`) VALUES (1);;'],
            'other table' => ['INSERT INTO `wp_users` (`a`) VALUES (1)'],
            'replace' => ['REPLACE INTO `__DOSYA_TABLE__` (`a`) VALUES (1)'],
            'lowercase head' => ['insert into `__DOSYA_TABLE__` (`a`) VALUES (1)'],
            'head only' => [$h . '('],
            'empty' => [''],
        ];
    }

    public function testMultiMegabyteStatementIsFast(): void
    {
        $cols = [self::col('id', true), self::col('content'), self::col('blob', false, true)];
        $rows = [];
        $text = str_repeat("Lorem ipsum 'dolor' sit \"amet\", \\ ünïcödé\n", 40);
        for ($i = 0; $i < 4000; $i++) {
            $rows[] = [(string) $i, $text . $i, random_bytes(200)];
        }
        $stmt = self::dumped($cols, $rows);
        $this->assertGreaterThan(8 * 1048576, strlen($stmt));
        $t = microtime(true);
        $this->assertTrue(DumpGrammar::isDumpedInsert($stmt));
        $elapsed = microtime(true) - $t;
        // One 1 MB statement is the dumper's target; 8 MB must still check in well under a second.
        $this->assertLessThan(2.0, $elapsed, sprintf('%.3fs for %d bytes', $elapsed, strlen($stmt)));
        $big = self::dumped([self::col('v')], [[str_repeat('\\', 3 * 1048576)]]);
        $t = microtime(true);
        $this->assertTrue(DumpGrammar::isDumpedInsert($big));
        $this->assertLessThan(2.0, microtime(true) - $t);
        fwrite(STDERR, sprintf("\n[DumpGrammar] %d-byte INSERT checked in %.1f ms\n", strlen($stmt), $elapsed * 1000));
    }
}
