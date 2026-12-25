<?php
namespace Dosya\Backup\Tests\integration\Db;

use Dosya\Backup\Archive\BackupReader;
use Dosya\Backup\Archive\FileSink;
use Dosya\Backup\Archive\FileSource;
use Dosya\Backup\Archive\Format;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Archive\VolumeSet;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\SearchReplace;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Tests\integration\DbTestCase;
use Dosya\Backup\Tests\integration\Support\Fixture;

/** A backup and a restore bring back exactly the values that were saved, for every type of column a server here has. */
final class RoundTripTypesTest extends DbTestCase
{
    private string $dir;
    private string $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/types-' . bin2hex(random_bytes(4));
        $this->target = $this->prefix . 'x';
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string,array{0:string,1:list<string>,2?:string}> definition, values as SQL, what to compare ({c} is the column) */
    public function types(): array
    {
        $bits = function (int $n): array { return ["b'0'", "b'1'", "b'" . str_repeat('1', $n) . "'", "b'1" . str_repeat('0', $n - 1) . "'"]; };
        $float = ['0', '-0e0', '0.1', '16777216', '-16777215', '1.17549435e-38', '3.4028234e38', '123456.789', '3.14159265'];
        $double = ['0', '0.1', '9007199254740993', '1.7976931348623157e308', '2.2250738585072014e-308', '-123456789.123456789', '3.141592653589793'];
        return [
            'bit(1)' => ['BIT(1)', $bits(1), '{c}+0'],
            'bit(8)' => ['BIT(8)', array_merge($bits(8), ["b'11001000'", "b'00110000'", '9', '10']), '{c}+0'],
            'bit(17)' => ['BIT(17)', $bits(17), '{c}+0'],
            'bit(63)' => ['BIT(63)', $bits(63), 'HEX({c}+0)'],
            'bit(64)' => ['BIT(64)', $bits(64), 'HEX({c}+0)'],
            'bit with a default' => ["BIT(1) NOT NULL DEFAULT b'1'", $bits(1), '{c}+0'],
            'binary' => ['BINARY(4)', ["'ab'", "0x00FF0030", "''"]],
            'varbinary' => ['VARBINARY(20)', ["0x00FF27225C0A1A", "''", "'0'"]],
            'blob' => ['BLOB', ["0x00FF27225C0A1A", "''"]],
            'geometry' => ['GEOMETRY', ["ST_GeomFromText('POINT(1 2)')", "ST_GeomFromText('LINESTRING(0 0,1 1.5,2 2)', 4326)"]],
            'point' => ['POINT', ["ST_GeomFromText('POINT(1.25 -2)')"]],
            'linestring' => ['LINESTRING', ["ST_GeomFromText('LINESTRING(0 0,1 1)')"]],
            'polygon' => ['POLYGON', ["ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))')"]],
            'multipoint' => ['MULTIPOINT', ["ST_GeomFromText('MULTIPOINT(0 0,1 1)')"]],
            'multilinestring' => ['MULTILINESTRING', ["ST_GeomFromText('MULTILINESTRING((0 0,1 1),(2 2,3 3))')"]],
            'multipolygon' => ['MULTIPOLYGON', ["ST_GeomFromText('MULTIPOLYGON(((0 0,1 0,1 1,0 0)))')"]],
            'geometrycollection' => ['GEOMETRYCOLLECTION', ["ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 1),LINESTRING(0 0,1 1))')"]],
            'json' => ['JSON', ["'{\"a\": [1, \"x\\\\\"y\", null], \"\u{fc}\": 1.50}'", "'\"\u{1f389}\"'", "'null'", "'12345678901234567890'"]],
            'enum' => ["ENUM('a','b''c','','\\\\','1','\u{fc},x')", ["'a'", "'b''c'", "''", "'\\\\'", "'1'", '1', "'\u{fc},x'"], 'CONCAT({c}+0,HEX({c}))'],
            'enum with a value it does not have' => ["ENUM('a','b')", ["'nope'", "'b'"], 'CONCAT({c}+0,HEX({c}))'],
            'set' => ["SET('a','b''c','\\\\')", ["'a,b''c'", "''", "'\\\\'", '7'], 'CONCAT({c}+0,HEX({c}))'],
            'float' => ['FLOAT', $float, '{c}*1e0'],
            'float(10,3)' => ['FLOAT(10,3)', ['1234567.891', '-0.125'], '{c}*1e0'],
            'double' => ['DOUBLE', $double],
            'double(20,4)' => ['DOUBLE(20,4)', ['1234567890123.4567']],
            'decimal' => ['DECIMAL(65,30)', ['12345678901234567890123456789012345.123456789012345678901234567891', '-0.5']],
            'unsigned bigint' => ['BIGINT UNSIGNED', ['18446744073709551615', '0']],
            'zerofill' => ['INT(8) UNSIGNED ZEROFILL', ['42']],
            'tinyint(1)' => ['TINYINT(1)', ['0', '1', '-128', '127']],
            'boolean' => ['BOOLEAN', ['TRUE', 'FALSE']],
            'year' => ['YEAR', ['0', '1901', '2155']],
            'time' => ['TIME(6)', ["'-838:59:59'", "'838:59:59'", "'-00:00:00.000001'", "'12:34:56.789012'"]],
            'date' => ['DATE', ["'0000-00-00'", "'2026-00-15'", "'9999-12-31'", "'1000-01-01'"]],
            'datetime' => ['DATETIME(6)', ["'0000-00-00 00:00:00'", "'2026-02-29 00:00:00'", "'2026-12-24 23:59:59.999999'"]],
            'timestamp' => ['TIMESTAMP(6) NULL', ["'0000-00-00 00:00:00'", "'2026-10-25 01:30:00.123456'", "'2038-01-19 03:14:07'"]],
            'text in latin1' => ['TEXT CHARACTER SET latin1 COLLATE latin1_german2_ci', ["'\u{fc}\u{20ac}'", "''"]],
            'text in ucs2' => ['VARCHAR(20) CHARACTER SET ucs2', ["'\u{fc}\u{4e2d}'"]],
            'text in utf8mb4_bin' => ['LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', ["'\u{1f389} \\\\ '' \" \\n \\r \\0 \\Z'", "'e\u{301}'"]],
            'char with spaces' => ['CHAR(5)', ["'a  '", "' b'"]],
            'uuid' => ['UUID', ["'123e4567-e89b-12d3-a456-426655440000'"]],
            'inet6' => ['INET6', ["'2001:db8::ff00:42:8329'", "'::ffff:192.0.2.1'"]],
            'inet4' => ['INET4', ["'192.0.2.1'"]],
            'vector' => ['VECTOR(3)', ['0x0000803F0000004000004040']],
            'invisible' => ['INT DEFAULT 7 INVISIBLE', ['5', '0']],
            'compressed (MariaDB)' => ['VARCHAR(500) COMPRESSED', ["REPEAT('ab', 200)"]],
            'mysql invisible' => ['INT DEFAULT 7 /*!80023 INVISIBLE */', ['5']],
        ];
    }

    /** @dataProvider types */
    public function testComesBackEqual(string $definition, array $values, string $compare = 'HEX({c})'): void
    {
        $table = $this->db->ident($this->prefix . 't');
        try {
            $this->db->exec("CREATE TABLE $table (id INT NOT NULL PRIMARY KEY, c $definition) DEFAULT CHARSET=utf8mb4");
        } catch (DbException $e) {
            $this->markTestSkipped('this server does not have it: ' . $e->getMessage());
        }
        $n = 0;
        foreach ($values as $v) {
            $this->db->exec("INSERT INTO $table (id, c) VALUES (" . ++$n . ", $v)");
        }
        if (stripos($definition, 'NOT NULL') === false) {
            $this->db->exec("INSERT INTO $table (id, c) VALUES (" . ++$n . ', NULL)');
        }
        $this->restore();
        $read = function (string $prefix) use ($compare): array {
            return $this->db->rows('SELECT id, ' . str_replace('{c}', '`c`', $compare) . ' AS v FROM ' . $this->db->ident($prefix . 't') . ' ORDER BY id');
        };
        $this->assertCount($n, $read($this->prefix));
        $this->assertSame($read($this->prefix), $read($this->target));
    }

    /** The next batch starts behind the last key, so a key has to come back from the server as exactly as a value. */
    public function testRowsByAKeyOfEveryKindAreAllThere(): void
    {
        foreach (['BIT(12)' => ['5', '10', '48', '200', '4095', '1000'], 'FLOAT' => ['16777216', '16777215', '16777214', '0.1', '0.2'],
            'DOUBLE' => ['0.1', '0.30000000000000004', '0.3'], 'BINARY(2)' => ['0x0000', '0x00FF', '0x3130'], 'DECIMAL(30,10)' => ['1.1', '10', '9']] as $type => $keys) {
            $table = $this->db->ident($this->prefix . 't');
            $this->db->exec("DROP TABLE IF EXISTS $table");
            $this->db->exec("CREATE TABLE $table (k $type NOT NULL, PRIMARY KEY (k))");
            $this->db->exec("INSERT INTO $table VALUES (" . implode('),(', $keys) . ')');
            $this->restore();
            $same = $this->db->value("SELECT COUNT(*) FROM $table a JOIN " . $this->db->ident($this->target . 't') . ' b ON a.k = b.k');
            $this->assertSame((string) count($keys), (string) $same, $type);
            $this->assertSame((string) count($keys), (string) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->ident($this->target . 't')), $type);
        }
    }

    /** Addresses are replaced row by row, and each row is found again by its key. */
    public function testAddressesAreReplacedInRowsWithSuchKeys(): void
    {
        foreach (['BIT(12)' => '200', 'FLOAT' => '16777215', 'BINARY(2)' => '0x3130'] as $type => $key) {
            $table = $this->db->ident($this->prefix . 't');
            $this->db->exec("DROP TABLE IF EXISTS $table");
            $this->db->exec("CREATE TABLE $table (k $type NOT NULL PRIMARY KEY, v TEXT)");
            $this->db->exec("INSERT INTO $table VALUES ($key, 'http://a.test/x')");
            (new SearchReplace($this->db))->run(SearchReplace::start([$this->prefix . 't']), ['http://a.test' => 'http://b.test'], Budget::unlimited(), function (): void {});
            $this->assertSame('http://b.test/x', $this->db->value("SELECT v FROM $table"), $type);
        }
    }

    /**
     * Up to version 0.3.2 a BIT was saved as the digits of its number, 200 as the bytes "200". Nothing else ever wrote a
     * BIT that way, so what those backups hold is certain.
     */
    public function testAnOlderBackupBringsItsBitsBack(): void
    {
        $table = $this->db->ident($this->prefix . 't');
        $this->db->exec("CREATE TABLE $table (id INT NOT NULL PRIMARY KEY, `on``,(` BIT(1) NOT NULL, b BIT(8), w BIT(64), raw VARBINARY(9), note TEXT)");
        $rows = ["(1, 0, 200, 18446744073709551615, 0x3130, '0x30,(')", "(2, 1, 48, 0, 0x30, 'it''s \\\\')", "(3, 0, NULL, 9223372036854775808, '', NULL)", "(4, 1, 0, 1, NULL, ')')"];
        $this->db->exec("INSERT INTO $table VALUES " . implode(',', $rows));
        $old = function (string $sql): string {
            // the numbers of the three columns, as those versions wrote them
            return (string) preg_replace_callback('/(\(\d,)([01]),(\d+|NULL),(\d+),/', function (array $m): string {
                $hex = function (string $v): string { return $v === 'NULL' ? $v : '0x' . bin2hex($v); };
                return $m[1] . $hex($m[2]) . ',' . $hex($m[3]) . ',' . $hex($m[4]) . ',';
            }, $sql, -1, $this->rewritten);
        };
        $this->restore($old);
        $this->assertSame(4, $this->rewritten, 'all four rows were in the old form');
        $all = function (string $prefix): array {
            return $this->db->rows('SELECT id, `on``,(` + 0 AS a, b + 0 AS b, HEX(w + 0) AS w, HEX(raw) AS raw, note FROM ' . $this->db->ident($prefix . 't') . ' ORDER BY id');
        };
        $this->assertSame($all($this->prefix), $all($this->target));
    }

    private int $rewritten = 0;

    /** @param callable|null $edit changes the statements of a data file first */
    private function restore(?callable $edit = null): void
    {
        [$m, $reader] = Fixture::dump($this->db, $this->dir . '/' . bin2hex(random_bytes(3)), 2);
        if ($edit !== null) {
            $dir = $this->dir . '/edited';
            mkdir($dir);
            $parts = [];
            $vs = new VolumeSet($m->meta['backup_id'], time(), 1 << 26, function (int $n, int $at) use ($dir): FileSink { return new FileSink(sprintf('%s/v%04d.dosya', $dir, $n), $at); },
                function (array $e) use (&$parts): void { $parts[] = $e; });
            $files = array_merge([$m->tables[$this->prefix . 't']['schema']], $m->tables[$this->prefix . 't']['parts']);
            foreach ($files as $i => $loc) {
                $vs->beginEntry($i === 0 ? Format::TYPE_DB_SCHEMA : Format::TYPE_DB_PART, sprintf('db/%st/%s.sql', $this->prefix, $i === 0 ? 'schema' : sprintf('part-%04d', $i)), 0644, time(), true);
                $vs->write($i === 0 ? $reader->readAll($loc) : $edit($reader->readAll($loc)));
                $vs->endEntry();
            }
            $vols = $vs->finish();
            $m = Manifest::fromEntries(['volumes' => $vols] + $m->meta, $parts);
            $reader = new BackupReader(function (string $b, int $v) use ($dir): FileSource { return new FileSource(sprintf('%s/v%04d.dosya', $dir, $v)); });
        }
        $imp = new DbImporter($this->db, $reader);
        $c = $imp->plan($m, [$this->prefix . 't'], $this->prefix, $this->target);
        do { $c = $imp->import($c, Budget::unlimited()); } while (empty($c['done']));
        $c = $imp->swap($c);
        $imp->finishSwap($c, function (string $w): void { $this->fail($w); });
        $imp->dropOld($c);
    }
}
