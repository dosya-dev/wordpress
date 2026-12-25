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
 * just its first words.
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
        return ['name' => $name, 'int' => $int, 'bit' => false, 'float' => false, 'binary' => $binary];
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

    /** Outside quotes the server and we must see the same words. Where it could see others there is no answer. @dataProvider readInAnotherWay */
    public function testTextTheServerCouldReadInAnotherWayIsRefused(string $sql): void
    {
        $this->assertNull(DumpGrammar::lex($sql));
        $this->assertNull(DumpGrammar::lex($sql, $at, false));
    }

    public function readInAnotherWay(): array
    {
        $out = [];
        foreach (['1e5from', '1E5FROM', '1e+5from', '1e-5from', '1.5from', '1.from', '.5from', '1.5e3from', '1.e3from', '.5e-3from', '1e5_x', '1.5$', "1.5\u{e9}", '`a`.1.5x', '(1e5from)',
            '\\Nfrom', '\\', "1 --\x7f x", "a\x7fb", "a\x00b", "a\x1bb",
            '/*!1e0references*/', '/*!500001e0references*/', '/*!0500001e0references*/', '/*!5 x*/', '/*!5000 x*/', '/*!50000x*/', '/*!5000000 x*/', '/*M!1000001e0references*/', '/*M!10 x*/'] as $sql) {
            $out[$sql] = [$sql];
        }
        return $out;
    }

    /** @dataProvider readTheSameWay */
    public function testNumbersNamesAndVersionsAreReadLikeTheServerDoes(string $sql, array $words): void
    {
        $toks = DumpGrammar::lex($sql);
        $this->assertSame($words, array_column((array) $toks, 1));
    }

    public function readTheSameWay(): array
    {
        return [
            'whole number' => ['1 x', ['1', 'X']],
            'fraction' => ['1.5 x', ['1', '.', '5', 'X']],
            'fraction with an exponent' => ['(1.5e3)', ['(', '1', '.', '5E3', ')']],
            'negative exponent' => ['-2.5e-3,x', ['-', '2', '.', '5E', '-', '3', ',', 'X']],
            'number before a name in quotes' => ['1e5`x`', ['1E5', '`x`']],
            'name that starts with digits' => ['2nd_id 2024_sales', ['2ND_ID', '2024_SALES']],
            'name that starts like an exponent' => ['1e 1efrom 1e_5', ['1E', '1EFROM', '1E_5']],
            'hexadecimal and binary' => ['0x1e5f 0b01 0x1e5from', ['0X1E5F', '0B01', '0X1E5FROM']],
            'letters beyond ascii' => ["caf\xc3\xa9 x", ["CAF\xc3\xa9", 'X']],
            'comment for every version' => ['/*! x*/', ['X']],
            'comment for a version' => ['/*!50100 x*/ y', ['X', 'Y']],
            'comment for a version of mariadb' => ['/*!100301 COMPRESSED*/ y', ['COMPRESSED', 'Y']],
            'comment for mariadb' => ['/*M!100301 COMPRESSED*/', ['COMPRESSED']],
            'anything in quotes' => ["`1e5from\x7f` '\x7f1.5x' /* 1e5from \x7f */", ["`1e5from\x7f`", "'\x7f1.5x'"]],
        ];
    }

    /** @dataProvider databases */
    public function testTakesTheNameOfTheDatabaseOutOfAView(string $select, string $without): void
    {
        $head = 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS ';
        $this->assertSame($head . $without, DumpGrammar::withoutDatabase($head . $select, 'sh`op'));
    }

    public function databases(): array
    {
        $same = function (string $s): array { return [$s, $s]; };
        return [
            'every table, mariadb' => ["select `sh``op`.`p`.`ID` AS `ID`,`j`.`c` AS `c` from (`sh``op`.`wp_posts` `p` join JSON_TABLE(`sh``op`.`p`.`meta`, '$[*]' COLUMNS (`c` int(11) PATH '$')) `j`)",
                "select `p`.`ID` AS `ID`,`j`.`c` AS `c` from (`wp_posts` `p` join JSON_TABLE(`p`.`meta`, '$[*]' COLUMNS (`c` int(11) PATH '$')) `j`)"],
            'its own function' => ['select `sh``op`.`wp_fn`(1) AS `x`', 'select `wp_fn`(1) AS `x`'],
            'nothing to take out' => $same('select `wp_posts`.`ID` AS `ID` from `wp_posts`'),
            'another database' => $same('select `x`.`t`.`ID` AS `ID` from `x`.`t`'),
            'a text' => ["select 'see `sh``op`.`wp_posts`' AS `t`,'`sh``op`.' AS `u` from `sh``op`.`wp_posts`", "select 'see `sh``op`.`wp_posts`' AS `t`,'`sh``op`.' AS `u` from `wp_posts`"],
            'a column of that name' => ['select `sh``op`.`p`.`sh``op` AS `sh``op` from `sh``op`.`wp_posts` `p`', 'select `p`.`sh``op` AS `sh``op` from `wp_posts` `p`'],
            // in front of a column the name stands for this table then
            'a table that goes by that name' => $same('select `sh``op`.`ID` AS `ID`,`p`.`ID` AS `x` from (`wp_posts` `sh``op` join `wp_posts` `p`)'),
            'a query of that name' => $same('with `sh``op` as (select 1 AS `ID`) select `sh``op`.`ID` AS `ID` from `sh``op`'),
            'what we cannot read' => $same('select "x" from `sh``op`.`wp_posts`'),
        ];
    }

    /** @dataProvider tableOptions */
    public function testTableOptionsAsAServerPrintsThem(string $tail, bool $accepted): void
    {
        $sql = 'CREATE TABLE `' . DbDumper::TABLE_TOKEN . "` (\n  `id` int(11) NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" . $tail;
        $this->assertSame($accepted, DumpGrammar::isDumpedCreateTable($sql));
    }

    public function tableOptions(): array
    {
        return [
            'compressed pages' => [" `PAGE_COMPRESSED`='1' `PAGE_COMPRESSION_LEVEL`='9'", true],
            'compressed pages of an older server' => [' `PAGE_COMPRESSED`=1', true],
            'encrypted' => [" `ENCRYPTED`=YES `ENCRYPTION_KEY_ID`=2 COMMENT='x'", true],
            'with history' => [' WITH SYSTEM VERSIONING', true],
            'with history in partitions' => [" COMMENT='x' WITH SYSTEM VERSIONING\n PARTITION BY SYSTEM_TIME \n(PARTITION `p0` HISTORY ENGINE = InnoDB,\n PARTITION `pn` CURRENT ENGINE = InnoDB)", true],
            'compressed pages in partitions' => [" `PAGE_COMPRESSED`='1'\n PARTITION BY HASH (`id`)\nPARTITIONS 2", true],
            'an option of an engine that reads elsewhere' => [" `CONNECTION`='mysql://other'", false],
            'a file elsewhere' => [" `DATA DIRECTORY`='/srv/other'", false],
            'a file elsewhere, unquoted' => [" DATA DIRECTORY='/srv/other'", false],
            'a file name' => [" `FILE_NAME`='/etc/passwd'", false],
            'an engine in backquotes' => [' `ENGINE`=FEDERATED', false],
            'other tables' => [' UNION=(`wp_users`)', false],
            'a list for a value' => [' `PAGE_COMPRESSED`=(1)', false],
            'no value' => [' `PAGE_COMPRESSED`', false],
            'half of the history clause' => [' WITH SYSTEM', false],
            'another WITH' => [' WITH x AS (`y`)', false],
            'rows behind it' => [' WITH SYSTEM VERSIONING AS TABLE `wp_users`', false],
        ];
    }

    /** @dataProvider olderBits */
    public function testBitsOfAnOlderBackupBecomeNumbers(string $columns, string $rows, string $expected): void
    {
        $head = 'INSERT INTO `' . DbDumper::TABLE_TOKEN . '` ' . $columns . ' VALUES ';
        $this->assertTrue(DumpGrammar::isDumpedInsert($head . $rows));
        $this->assertSame($head . $expected, DumpGrammar::withBitsAsNumbers($head . $rows, ['b', 'c`,(']));
        $this->assertTrue(DumpGrammar::isDumpedInsert($head . $expected));
    }

    public function olderBits(): array
    {
        return [
            'one' => ['(`b`)', '(0x30);', '(0);'],
            'several rows' => ['(`a`,`b`,`c``,(`)', "(0x30,0x323030,0x31),(-1,NULL,0x3138),('0x30',0x30,0x30)", "(0x30,200,1),(-1,NULL,18),('0x30',0,0)"],
            'new form' => ['(`a`,`b`)', '(0x31,200),(1,0);', '(0x31,200),(1,0);'],
            'no bits' => ['(`a`)', '(0x30)', '(0x30)'],
            'text that looks like rows' => ['(`a`,`b`)', "('),(0x30,0x30\\'',0x31)", "('),(0x30,0x30\\'',1)"],
            'not the digits of a number' => ['(`b`)', '(0x41),(0x3)', '(0x41),(0x3)'],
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
