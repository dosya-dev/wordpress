<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Db\Db;
use Dosya\Backup\Db\DbDumper;
use Dosya\Backup\Db\Escape;
use PHPUnit\Framework\TestCase;

/** What a backup keeps of the text SHOW CREATE VIEW prints: everything but the definer and the name of the database. */
final class ViewDefinitionTest extends TestCase
{
    /** @dataProvider printed */
    public function testOnlyTheDefinerAndTheDatabaseAreTakenOut(string $printed, string $kept): void
    {
        $db = new class($printed) implements Db {
            private string $printed;
            public function __construct(string $printed) { $this->printed = $printed; }
            public function exec(string $sql): int { return 0; }
            public function rows(string $sql): array { return [['View' => 'wp_v', 'Create View' => $this->printed, 'character_set_client' => 'utf8mb4', 'collation_connection' => 'utf8mb4_general_ci']]; }
            public function value(string $sql) { return 'shop'; }
            public function quote(?string $v): string { return $v === null ? 'NULL' : "'" . Escape::mysql($v) . "'"; }
            public function ident(string $name): string { return '`' . str_replace('`', '``', $name) . '`'; }
            public function prefix(): string { return 'wp_'; }
            public function serverVersion(): string { return '10.6'; }
            public function charset(): string { return 'utf8mb4'; }
            public function setCharset(string $charset): void {}
        };
        $this->assertSame($kept, DbDumper::viewDefinition($db, 'wp_v'));
    }

    public function printed(): array
    {
        $kept = 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS select 1 AS `1`';
        $by = function (string $definer) use ($kept): array {
            return [str_replace('UNDEFINED ', "UNDEFINED DEFINER=$definer ", $kept), $kept];
        };
        $text = "select 'SET DEFINER=root@localhost' AS `a`,' DEFINER = `a`@`b` SQL SECURITY DEFINER VIEW' AS `b`,'see `shop`.`wp_posts`' AS `c`";
        $head = 'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `wp_v` AS ';
        return [
            'user and host' => $by('`root`@`localhost`'),
            'user with the name of the database' => $by('`shop`@`%`'),
            'user with a name that needs care' => $by('`a``b @ c`@`10.0.0.0/255.255.255.0`'),
            'user without a name' => $by('``@`localhost`'),
            'role, mariadb' => $by('`editors`'),
            'names without quotes' => $by('root@localhost'),
            'names in single quotes' => $by("'root'@'local host'"),
            'other words in front' => ['CREATE ALGORITHM=MERGE DEFINER=`root`@`localhost` SQL SECURITY INVOKER VIEW `wp_v` AS select 1 AS `1`', 'CREATE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW `wp_v` AS select 1 AS `1`'],
            'texts' => [$head . $text, str_replace(' DEFINER=`root`@`localhost`', '', $head) . $text],
            'user and database of one name, mariadb' => [str_replace('`root`@', '`shop`@', $head) . 'select `shop`.`wp_posts`.`ID` AS `ID` from `shop`.`wp_posts`', str_replace(' DEFINER=`root`@`localhost`', '', $head) . 'select `wp_posts`.`ID` AS `ID` from `wp_posts`'],
            'database, mariadb' => [$head . 'select `shop`.`wp_posts`.`shop` AS `shop` from `shop`.`wp_posts`', str_replace(' DEFINER=`root`@`localhost`', '', $head) . 'select `wp_posts`.`shop` AS `shop` from `wp_posts`'],
        ];
    }
}
