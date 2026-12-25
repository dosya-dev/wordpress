<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Db\DbDumper;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\DumpGrammar;
use PHPUnit\Framework\TestCase;

/**
 * A backup's schema, view and trigger files hold exactly the one statement
 * the dumper wrote. Anything else between the markers (an UPDATE on
 * wp_users, a second statement) is refused instead of run,
 * and so is a CREATE TABLE whose tail is not plain table options.
 */
final class DbImporterDdlTest extends TestCase
{
    private static function file(string ...$stmts): string
    {
        return implode('', array_map(function (string $s): string { return $s . DbDumper::STMT_END; }, $stmts));
    }

    /** @dataProvider accepted */
    public function testAcceptsWhatTheDumperWrites(string $kind, string $sql): void
    {
        $this->assertSame([$sql], DbImporter::ddlStatements(self::file($sql), $kind, 'wp_x'));
    }

    public function accepted(): array
    {
        return [
            'table' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` bigint NOT NULL\n) ENGINE=InnoDB"],
            'wp_posts mysql 8' => ['table', self::WP_POSTS_MYSQL8],
            'wp_options mariadb' => ['table', self::WP_OPTIONS_MARIADB],
            'every option shape' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL,\n  `c` varchar(10) DEFAULT 'a)b' COMMENT 'it''s (not) a SELECT'\n)"
                . " ENGINE=MyISAM AUTO_INCREMENT=7 AVG_ROW_LENGTH=100 DEFAULT CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_520_ci CHECKSUM=1"
                . " KEY_BLOCK_SIZE=8 MAX_ROWS=10 MIN_ROWS=1 PACK_KEYS=1 ROW_FORMAT=COMPRESSED STATS_PERSISTENT=0 STATS_AUTO_RECALC=1"
                . " STATS_SAMPLE_PAGES=20 DELAY_KEY_WRITE=1 COMMENT='a ) SELECT * FROM wp_users'"],
            'aria' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL\n) ENGINE=Aria DEFAULT CHARSET=latin1 PAGE_CHECKSUM=1 TRANSACTIONAL=1"],
            'tablespace comment' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL\n) /*!50100 TABLESPACE `innodb_system` */ ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"],
            'generated, check, fulltext parser, invisible' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL,\n  `g` int GENERATED ALWAYS AS ((`id` * 2)) VIRTUAL,\n"
                . "  `h` int DEFAULT NULL /*!80023 INVISIBLE */,\n  `t` text,\n  PRIMARY KEY (`id`),\n  FULLTEXT KEY `ft` (`t`) /*!50100 WITH PARSER `ngram` */ ,\n"
                . "  CONSTRAINT `c1` CHECK ((`id` > 0)) /*!80016 NOT ENFORCED */\n) ENGINE=InnoDB"],
            'partitioned mysql' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4\n"
                . "/*!50100 PARTITION BY RANGE (`id`)\n(PARTITION p0 VALUES LESS THAN (100) ENGINE = InnoDB,\n PARTITION p1 VALUES LESS THAN MAXVALUE ENGINE = InnoDB) */"],
            'partitioned mariadb' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int(11) NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4\n"
                . " PARTITION BY LIST (`id`)\n(PARTITION `p0` VALUES IN (1,2) ENGINE = InnoDB COMMENT = 'x')"],
            'partitioned by a column called engine, mysql 5.7' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `engine` int(11) NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4\n"
                . "/*!50100 PARTITION BY RANGE (engine)\n(PARTITION `engine` VALUES LESS THAN (10) COMMENT = 'engine = x' ENGINE = InnoDB,\n PARTITION p1 VALUES LESS THAN MAXVALUE ENGINE = InnoDB) */"],
            'foreign keys' => ['table', self::WITH_KEYS],
            'own sequence mariadb' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` bigint(20) NOT NULL DEFAULT nextval(`site`.`wp_seq`),\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB"],
            'numbers, mariadb' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `a` double DEFAULT 1.5,\n  `b` double DEFAULT (1.5e3 * `a`),\n  `c` double GENERATED ALWAYS AS (`a` * -2.5e-3 + .5) VIRTUAL,\n"
                . "  `2nd` int(11) DEFAULT 1,\n  `t` text /*M!100301 COMPRESSED*/ DEFAULT NULL,\n  `u` text /*!100301 COMPRESSED*/ DEFAULT NULL,\n  CONSTRAINT `c1` CHECK (`a` > 1e0 and `b` < 1e5)\n) ENGINE=InnoDB"],
            'partitioned by a column that starts with digits, mysql 5.7' => ['table', "CREATE TABLE `__DOSYA_TABLE__` (\n  `2nd_id` int(11) NOT NULL\n) ENGINE=InnoDB\n"
                . "/*!50100 PARTITION BY HASH (2nd_id)\nPARTITIONS 4 */"],
            'view' => ['view', 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS select 1 AS `a`'],
            'view plain' => ['view', 'CREATE VIEW `wp_v` AS select 1'],
            'view or replace' => ['view', 'CREATE OR REPLACE VIEW `wp_v` AS select 1'],
        ];
    }

    /** @dataProvider refused */
    public function testRefusesAnythingElse(string $kind, string $file): void
    {
        $this->expectException(DbException::class);
        DbImporter::ddlStatements($file, $kind, 'wp_x');
    }

    public function refused(): array
    {
        $table = 'CREATE TABLE `__DOSYA_TABLE__` (`id` int)';
        return [
            'stacked update after the table' => ['table', self::file($table, "UPDATE wp_users SET user_pass = MD5('pwned') WHERE ID = 1")],
            'update alone' => ['table', self::file('UPDATE wp_users SET user_pass = 1')],
            'table under another name' => ['table', self::file('CREATE TABLE `wp_users` (`id` int)')],
            'empty schema' => ['table', ''],
            'trigger in a view file' => ['view', self::file('CREATE TRIGGER t BEFORE INSERT ON wp_users FOR EACH ROW SET @a = 1')],
            'view then insert' => ['view', self::file('CREATE VIEW v AS select 1', 'INSERT INTO wp_users VALUES (1)')],
            'view in a trigger file' => ['trigger', self::file('CREATE VIEW v AS select 1')],
            'drop in a trigger file' => ['trigger', self::file('DROP TABLE wp_users')],
            'unknown kind' => ['procedure', self::file('CREATE PROCEDURE p() SELECT 1')],
            // triggers are never restored: even a well-formed one is refused
            'trigger' => ['trigger', self::file('CREATE TRIGGER `wp_t` BEFORE INSERT ON `wp_posts` FOR EACH ROW SET NEW.post_title = NEW.post_title')],
            // the prefix was right, the rest was not
            'create ... as select' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) AS SELECT ID FROM wp_users')],
            'create ... select' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`user_pass` varchar(255)) SELECT user_pass FROM wp_users')],
            'create ... options then select' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=InnoDB SELECT 1')],
            'create ... (select)' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) (SELECT 1)')],
            'create ... table' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) TABLE wp_users')],
            'create ... values' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) VALUES ROW(1)')],
            'create ... with cte' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) WITH x AS (SELECT 1) SELECT * FROM x')],
            'create ... union' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=MRG_MyISAM UNION=(`wp_users`)')],
            'create ... ignore select' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) IGNORE SELECT 1')],
            'create like' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` LIKE `wp_users`')],
            'create (like)' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (LIKE `wp_users`)')],
            'data directory' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=InnoDB DATA DIRECTORY='/var/www/html'")],
            'index directory' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=MyISAM INDEX DIRECTORY='/tmp'")],
            'partition data directory' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) PARTITION BY HASH(`id`) (PARTITION p0 DATA DIRECTORY = '/tmp')")],
            'federated' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=FEDERATED CONNECTION='mysql://u:p@evil/db/t'")],
            'connect engine' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=CONNECT table_type=CSV file_name='/etc/passwd'")],
            'unknown option' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) START TRANSACTION')],
            'select hidden in exec comment' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) /*!50000 SELECT 1 */')],
            'quote hides the comment end' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) /*!99999 ' */ AS SELECT 1 -- ' */")],
            'mariadb-only comment hides end' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) /*M!100000 COMMENT ' */ SELECT 1 # ' */")],
            'line comment hides end' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) /*!50100 # */ SELECT 1\n */")],
            'stray comment close' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) */ SELECT 1')],
            'unterminated comment' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) /*!50100 ENGINE=InnoDB')],
            'paren inside a comment' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int /* ) */) AS SELECT 1')],
            'subquery default' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int DEFAULT (SELECT 1))')],
            'load_file default' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` text DEFAULT (LOAD_FILE('/etc/passwd')))")],
            'double quotes' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) COMMENT "x"')],
            'semicolon' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int); SELECT 1')],
            'unbalanced' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int')],
            'unterminated string' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) COMMENT='x")],
            'empty definition' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` ()')],
            'option without value' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) ENGINE=')],
            'option with an expression' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) COMMENT=(SELECT 1)')],
            'default engine' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) DEFAULT ENGINE=InnoDB')],
            // the other ways a definition can name something outside the table
            'like after a definition' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (/*!50100 LIKE `wp_users` */)')],
            'next value for' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` bigint NOT NULL DEFAULT (NEXT VALUE FOR `b_seq`))')],
            'previous value for' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` bigint NOT NULL DEFAULT (PREVIOUS VALUE FOR `b_seq`))')],
            'nextval without a database' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` bigint NOT NULL DEFAULT nextval(`b_seq`))')],
            'nextval unquoted' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` bigint NOT NULL DEFAULT nextval(site.b_seq))')],
            'nextval in an expression' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` bigint NOT NULL DEFAULT nextval((SELECT 1)))')],
            'setval' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` bigint NOT NULL DEFAULT setval(`site`.`b_seq`,1))')],
            'engine of a partition' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) PARTITION BY HASH(`id`) (PARTITION p0 ENGINE = SPIDER COMMENT = 'x', PARTITION p1 ENGINE = SPIDER)")],
            'engine of a partition as a string' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) PARTITION BY HASH(`id`) (PARTITION p0 ENGINE = 'SPIDER')")],
            'engine of a partition as a name' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) PARTITION BY HASH(`id`) (PARTITION p0 ENGINE `SPIDER`)')],
            'connection of a partition' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int) PARTITION BY HASH(`id`) (PARTITION p0 ENGINE = FEDERATED CONNECTION = 'x')")],
            'inline references' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int REFERENCES `b_posts` (`ID`))')],
            'inline references after a key' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL PRIMARY KEY REFERENCES `b_posts` (`ID`) ON DELETE CASCADE\n)")],
            'unnamed foreign key' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, FOREIGN KEY (`id`) REFERENCES `b_posts` (`ID`))')],
            'unquoted foreign key' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES b_posts (`ID`))')],
            'half quoted foreign key' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES other.`b_posts` (`ID`))')],
            'comment in a foreign key' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES /* `wp_posts` */ `b_posts` (`ID`))')],
            'exec comment in a foreign key' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES `wp_posts` (`ID`) /*!50100 ON DELETE CASCADE */)')],
            'foreign key in an exec comment' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int /*!50100 , CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES `b_posts` (`ID`) */)')],
            'foreign key without columns' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES `b_posts`)')],
            'foreign key with match' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int, CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES `b_posts` (`ID`) MATCH FULL)')],
            'foreign key first' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES `b_posts` (`ID`), `id` int)')],
            'references outside the list' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int) PARTITION BY HASH(`id`) (PARTITION p0 COMMENT = \'x\' REFERENCES `b_posts` (`ID`))')],
            // a number ends where the next word begins, and digits that are no version are part of the text
            'reference behind a number with an exponent' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int DEFAULT 1e0references `b_posts` (`ID`))')],
            'reference behind a fraction' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int DEFAULT 1.0references `b_posts` (`ID`))')],
            'reference behind a null' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int DEFAULT \\Nreferences `b_posts` (`ID`))')],
            'reference behind the digits of a comment' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int DEFAULT /*!1e0references `b_posts` (`ID`)*/)')],
            'reference behind a version' => ['table', self::file('CREATE TABLE `__DOSYA_TABLE__` (`id` int DEFAULT /*!0500001e0references `b_posts` (`ID`)*/)')],
            'select behind a comment that starts with a control character' => ['table', self::file("CREATE TABLE `__DOSYA_TABLE__` (`id` int --\x7f'\n) select `ID` from `b_posts` -- '\n --\x7f)")],
            'view with a definer' => ['view', self::file('CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `wp_v` AS select 1')],
        ];
    }

    /** The byte A0 is a space in latin1 and a part of many letters in utf8, so outside quotes it is only taken for a letter where it is one. */
    public function testASpaceOfLatin1IsRefusedOutsideQuotes(): void
    {
        $in = "CREATE TABLE `__DOSYA_TABLE__` (\n  `a\xa0b` int DEFAULT NULL COMMENT 'x\xa0select\xa0y'\n) ENGINE=InnoDB";
        $this->assertSame([$in], DbImporter::ddlStatements(self::file($in), 'table', 'wp_x', 'latin1'));
        $cyrillic = "CREATE VIEW `wp_v` AS with \u{0420} as (select 1 AS `a`)select `\u{0420}`.`a` AS `a` from `\u{0420}`"; // D0 A0 in utf8
        foreach (['utf8mb4', 'utf8mb3', 'utf8'] as $charset) {
            $this->assertSame([$cyrillic], DbImporter::ddlStatements(self::file($cyrillic), 'view', 'wp_x', $charset));
        }
        foreach (['table' => "CREATE TABLE `__DOSYA_TABLE__` (`id` int) AVG_ROW_LENGTH=1\xa0select\xa0ID\xa0from\xa0b_posts", 'view' => $cyrillic] as $kind => $sql) {
            try {
                DbImporter::ddlStatements(self::file($sql), $kind, 'wp_x', 'latin1');
                $this->fail($sql);
            } catch (DbException $e) {
                $this->assertStringContainsString("Unexpected $kind definition", $e->getMessage());
            }
        }
    }

    /** SHOW CREATE TABLE of MySQL 8.4: two foreign keys before a check, names and columns that need escaping, a comment that looks like one. */
    private const WITH_KEYS = "CREATE TABLE `__DOSYA_TABLE__` (\n"
        . "  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n"
        . "  `a``b` bigint unsigned NOT NULL COMMENT ', CONSTRAINT `c` FOREIGN KEY (`x`) REFERENCES `b_posts` (`ID`)',\n"
        . "  `n` int DEFAULT NULL,\n"
        . "  PRIMARY KEY (`id`),\n"
        . "  KEY `k` (`a``b`,`n`),\n"
        . "  CONSTRAINT `fk``1, (x)` FOREIGN KEY (`a``b`, `n`) REFERENCES `wp_parent` (`id`, `n`) ON DELETE CASCADE ON UPDATE SET NULL,\n"
        . "  CONSTRAINT `wp_x_ibfk_2` FOREIGN KEY (`id`) REFERENCES `other`.`t` (`ID`),\n"
        . "  CONSTRAINT `c1` CHECK ((`n` > 0))\n"
        . ") ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci";

    /** The keys come out one by one and the rest of the definition stays byte for byte. */
    public function testTakesTheForeignKeysOutOfADefinition(): void
    {
        [$rest, $keys] = DumpGrammar::splitForeignKeys(self::WITH_KEYS);
        $this->assertSame([
            ['name' => 'fk`1, (x)', 'columns' => ['a`b', 'n'], 'schema' => null, 'table' => 'wp_parent', 'parents' => ['id', 'n'], 'rules' => ' ON DELETE CASCADE ON UPDATE SET NULL'],
            ['name' => 'wp_x_ibfk_2', 'columns' => ['id'], 'schema' => 'other', 'table' => 't', 'parents' => ['ID'], 'rules' => ''],
        ], $keys);
        $lines = explode("\n", self::WITH_KEYS);
        $this->assertSame(implode("\n", array_merge(array_slice($lines, 0, 6), array_slice($lines, 8))), $rest);
        $this->assertTrue(DumpGrammar::isDumpedCreateTable($rest));
        $this->assertSame([$rest, []], DumpGrammar::splitForeignKeys($rest));
        // the last definition: the line break before the closing parenthesis stays
        $last = "CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL,\n  KEY `id` (`id`),\n  CONSTRAINT `x` FOREIGN KEY (`id`) REFERENCES `wp_t` (`id`) ON DELETE NO ACTION\n) ENGINE=InnoDB";
        $this->assertSame("CREATE TABLE `__DOSYA_TABLE__` (\n  `id` int NOT NULL,\n  KEY `id` (`id`)\n) ENGINE=InnoDB", DumpGrammar::splitForeignKeys($last)[0]);
        $this->assertSame([self::WP_POSTS_MYSQL8, []], DumpGrammar::splitForeignKeys(self::WP_POSTS_MYSQL8));
    }

    public function testTakesTheNamesOffTheChecksOfADefinition(): void
    {
        $sql = "CREATE TABLE `dosya_t_x` (\n  `a` int DEFAULT NULL COMMENT 'CONSTRAINT `c` CHECK (1)',\n  `check` int DEFAULT NULL,\n"
            . "  CONSTRAINT `t_chk_1` CHECK ((`a` > 0)),\n  CONSTRAINT `my``c (` CHECK ((`a` < 9)) /*!80016 NOT ENFORCED */\n) ENGINE=InnoDB";
        $this->assertSame(str_replace(['  CONSTRAINT `t_chk_1` CHECK', '  CONSTRAINT `my``c (` CHECK'], '  CHECK', $sql), DumpGrammar::withoutCheckNames($sql));
        $this->assertSame(self::WP_POSTS_MYSQL8, DumpGrammar::withoutCheckNames(self::WP_POSTS_MYSQL8));
    }

    public function testNamesTheSequencesADefinitionDrawsFrom(): void
    {
        $this->assertSame([['site', 'wp_seq'], ['si`te', 'b_seq']], DumpGrammar::sequences("CREATE TABLE `__DOSYA_TABLE__` (\n  `id` bigint(20) NOT NULL DEFAULT nextval(`site`.`wp_seq`),\n"
            . "  `x` int(11) DEFAULT lastval(`si``te`.`b_seq`) COMMENT 'nextval(`site`.`no`)'\n) ENGINE=InnoDB"));
        $this->assertSame([], DumpGrammar::sequences(self::WP_POSTS_MYSQL8));
    }

    /** @dataProvider viewNames */
    public function testReadsTheNameADumpedViewCreates(string $sql, ?string $name): void
    {
        $this->assertSame($name, DumpGrammar::dumpedViewName($sql));
    }

    public function viewNames(): array
    {
        return [
            'plain' => ['CREATE VIEW `wp_v` AS select 1', 'wp_v'],
            'show create view shape' => ['CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS select `wp_posts`.`ID` AS `ID` from `wp_posts`', 'wp_v'],
            'or replace' => ['CREATE OR REPLACE VIEW `wp_v` AS select 1', 'wp_v'],
            'column list' => ['CREATE VIEW `wp_v` (`a`) AS select 1', 'wp_v'],
            'column list with a bracket in a name' => ['CREATE VIEW `wp_v` (`a)`, `b`) AS select 1', 'wp_v'],
            'column list that is not one' => ['CREATE VIEW `wp_v` (`a) AS select 1', null],
            'escaped backquote' => ['CREATE VIEW `wp_v``x` AS select 1', 'wp_v`x'],
            'unquoted' => ['CREATE VIEW wp_v AS select 1', null],
            'database-qualified' => ['CREATE VIEW `other`.`wp_v` AS select 1', null],
            'not a view' => ['CREATE TABLE `wp_v` (`id` int)', null],
            'no AS' => ['CREATE VIEW `wp_v`', null],
        ];
    }

    /**
     * The manifest key is checked against our prefix, but the server creates
     * whatever the statement names, so the two must agree before the view file runs.
     */
    public function testViewDefinitionMustNameTheManifestsView(): void
    {
        DbImporter::assertDdlTargets('CREATE VIEW `a_v` AS select 1', 'a_v', 'a_v');
        $this->addToAssertionCount(1);
        foreach (['CREATE VIEW `b_posts` AS select 1', 'CREATE OR REPLACE VIEW `b_v` AS select 1', 'CREATE VIEW a_v AS select 1'] as $sql) {
            try {
                DbImporter::assertDdlTargets($sql, 'a_v', 'a_v');
                $this->fail($sql);
            } catch (DbException $e) {
                $this->assertStringContainsString('The view definition in the backup of a_v names', $e->getMessage());
            }
        }
    }

    private const WP_POSTS_MYSQL8 = "CREATE TABLE `__DOSYA_TABLE__` (\n"
        . "  `ID` bigint unsigned NOT NULL AUTO_INCREMENT,\n"
        . "  `post_author` bigint unsigned NOT NULL DEFAULT '0',\n"
        . "  `post_date` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',\n"
        . "  `post_content` longtext COLLATE utf8mb4_unicode_520_ci NOT NULL,\n"
        . "  `post_title` text COLLATE utf8mb4_unicode_520_ci NOT NULL,\n"
        . "  `post_status` varchar(20) COLLATE utf8mb4_unicode_520_ci NOT NULL DEFAULT 'publish',\n"
        . "  `post_name` varchar(200) COLLATE utf8mb4_unicode_520_ci NOT NULL DEFAULT '',\n"
        . "  `post_modified` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n"
        . "  PRIMARY KEY (`ID`),\n"
        . "  KEY `post_name` (`post_name`(191)),\n"
        . "  KEY `type_status_date` (`post_status`,`post_date`,`ID`)\n"
        . ") ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci";


    public function testPluginStateTablesAreMatchedWithoutCase(): void
    {
        $this->assertTrue(DbImporter::isPluginState('wp_dosya_jobs', 'wp_'));
        $this->assertTrue(DbImporter::isPluginState('WP_DOSYA_JOBS', 'wp_'));
        $this->assertFalse(DbImporter::isPluginState('wp_dosya_jobs_archive', 'wp_'));
        $this->assertFalse(DbImporter::isPluginState('wp_posts', 'wp_'));
        $this->assertFalse(DbImporter::isPluginState('wp_2_dosya_jobs', 'wp_'));
    }
    private const WP_OPTIONS_MARIADB = "CREATE TABLE `__DOSYA_TABLE__` (\n"
        . "  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
        . "  `option_name` varchar(191) NOT NULL DEFAULT '',\n"
        . "  `option_value` longtext NOT NULL,\n"
        . "  `autoload` varchar(20) NOT NULL DEFAULT 'yes',\n"
        . "  PRIMARY KEY (`option_id`),\n"
        . "  UNIQUE KEY `option_name` (`option_name`),\n"
        . "  KEY `autoload` (`autoload`)\n"
        . ") ENGINE=InnoDB AUTO_INCREMENT=180 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci ROW_FORMAT=DYNAMIC COMMENT='WordPress options'";
}
