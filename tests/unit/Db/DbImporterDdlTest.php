<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Db\DbDumper;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use PHPUnit\Framework\TestCase;

/**
 * A backup's schema, view and trigger files hold exactly the one statement
 * the dumper wrote. Anything else between the markers (an UPDATE on
 * wp_users, a second statement) is refused instead of run (report 2026-12-04).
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
            'view' => ['view', 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS select 1 AS `a`'],
            'view plain' => ['view', 'CREATE VIEW `wp_v` AS select 1'],
            'view or replace' => ['view', 'CREATE OR REPLACE VIEW `wp_v` AS select 1'],
            'trigger' => ['trigger', 'CREATE TRIGGER `wp_t` BEFORE INSERT ON `wp_posts` FOR EACH ROW SET NEW.post_title = NEW.post_title'],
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
        ];
    }
}
