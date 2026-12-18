<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Db\DbException;
use Dosya\Backup\Db\DbImporter;
use Dosya\Backup\Db\TableNames;
use PHPUnit\Framework\TestCase;

/**
 * A restore only ever creates, replaces or drops tables under this install's
 * own prefix. On a shared database a manifest naming another install's
 * b_posts would otherwise be swapped over and dropped (report
 * ct_9EQcP49JuaICozePG1Rkp, 2026-12-16).
 */
final class TableNamesTest extends TestCase
{
    private const LOC = ['b' => 'x', 'v' => 1, 'ho' => 64];

    private static function manifest(array $tables, array $views = [], string $prefix = 'a_'): Manifest
    {
        $t = [];
        foreach ($tables as $name) {
            $t[$name] = ['schema' => self::LOC, 'parts' => [self::LOC]];
        }
        return Manifest::fromArray(['format' => 1, 'meta' => ['backup_id' => str_repeat('a', 32), 'created' => 1, 'kind' => 'full',
            'site' => ['home' => 'http://old.test', 'abspath' => '/var/www/old/', 'prefix' => $prefix], 'volumes' => []],
            'files' => [], 'tables' => $t, 'views' => array_fill_keys($views, self::LOC), 'triggers' => [], 'warnings' => []]);
    }

    /** @dataProvider accepted */
    public function testOwnTablesAreAccepted(array $tables, string $oldPrefix, string $newPrefix, array $views = []): void
    {
        TableNames::assertRestorable(self::manifest($tables, $views, $oldPrefix), $oldPrefix, $newPrefix);
        $this->addToAssertionCount(1);
    }

    public function accepted(): array
    {
        return [
            'same prefix' => [['a_posts', 'a_options', 'a_postmeta'], 'a_', 'a_'],
            'migration maps the old prefix onto ours' => [['wp_posts', 'wp_options'], 'wp_', 'a_'],
            'multisite blog tables share the base prefix' => [['wp_users', 'wp_2_posts', 'wp_2_options', 'wp_13_postmeta'], 'wp_', 'wp_'],
            'multisite tables mapped onto a new base prefix' => [['wp_2_posts', 'wp_sitemeta'], 'wp_', 'b_'],
            'plugin tables' => [['a_woocommerce_order_items', 'a_actionscheduler_actions'], 'a_', 'a_'],
            'own views' => [['a_posts'], 'a_', 'a_', ['a_v_recent']],
            'longest allowed name' => [['a_' . str_repeat('x', TableNames::MAX_LENGTH - 2)], 'a_', 'a_'],
            'manifest name already under our prefix' => [['a_posts'], 'wp_', 'a_'],
        ];
    }

    /** @dataProvider refused */
    public function testForeignOrMalformedNamesAreRefused(array $tables, string $oldPrefix, string $newPrefix, string $message, array $views = []): void
    {
        try {
            TableNames::assertRestorable(self::manifest($tables, $views, $oldPrefix), $oldPrefix, $newPrefix);
            $this->fail('no exception');
        } catch (DbException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function refused(): array
    {
        return [
            // the report's case: install A (a_) restores an archive naming install B's tables
            'other install, same database' => [['a_posts', 'b_posts', 'b_options'], 'a_', 'a_', 'does not belong to this site (table prefix "a_")'],
            'other install alone' => [['b_options'], 'a_', 'a_', '"b_options"'],
            'archive claims the other prefix as its own but maps nothing' => [['b_posts'], 'c_', 'a_', '"b_posts"'],
            'unmapped table stays foreign in a migration' => [['wp_posts', 'xp_posts'], 'wp_', 'a_', '"xp_posts"'],
            'case is not ours' => [['A_posts'], 'a_', 'a_', '"A_posts"'],
            'prefix alone is not a table' => [['a_'], 'a_', 'a_', 'does not belong'],
            'shorter than the prefix' => [['a'], 'a_', 'a_', 'does not belong'],
            'empty name' => [[''], 'a_', 'a_', 'invalid name'],
            'quoting and a second statement' => [['a_posts`; DROP TABLE `b_posts'], 'a_', 'a_', 'invalid name'],
            'dot-qualified' => [['otherdb.a_posts'], 'a_', 'a_', 'invalid name'],
            'spaces' => [['a_posts x'], 'a_', 'a_', 'invalid name'],
            'unicode' => [['a_pösts'], 'a_', 'a_', 'invalid name'],
            'too long' => [['a_' . str_repeat('x', TableNames::MAX_LENGTH - 1)], 'a_', 'a_', 'invalid name'],
            'mapping makes it too long' => [['w_' . str_repeat('x', TableNames::MAX_LENGTH - 2)], 'w_', 'longer_', 'invalid name'],
            'foreign view' => [['a_posts'], 'a_', 'a_', 'names the view "b_posts"', ['b_posts']],
            'malformed view' => [['a_posts'], 'a_', 'a_', 'names a view with an invalid name', ['a_v; DROP VIEW b_v']],
        ];
    }

    public function testStagingNamesDerivedFromOwnTablesArePlainIdentifiers(): void
    {
        foreach (['a_posts', 'wp_2_options', 'a_' . str_repeat('x', 62)] as $t) {
            foreach ([DbImporter::shadowName($t), DbImporter::oldName($t)] as $derived) {
                $this->assertTrue(TableNames::isPlain($derived), $derived);
                $this->assertStringStartsWith('dosya_', $derived);
            }
        }
    }

    public function testAForeignNameNeverReachesAStagingName(): void
    {
        // the plan is refused as a whole on the first foreign name, so no shadow or old name is derived from it
        $this->expectException(DbException::class);
        $this->expectExceptionMessage('"b_posts"');
        TableNames::assertRestorable(self::manifest(['a_options', 'a_posts', 'b_posts', 'a_postmeta']), 'a_', 'a_');
    }

    public function testIsOwnIsAnExactPrefixMatch(): void
    {
        $this->assertTrue(TableNames::isOwn('a_posts', 'a_'));
        $this->assertTrue(TableNames::isOwn('wp_2_posts', 'wp_'));
        $this->assertFalse(TableNames::isOwn('b_posts', 'a_'));
        $this->assertFalse(TableNames::isOwn('A_posts', 'a_'));
        $this->assertFalse(TableNames::isOwn('a_', 'a_'));
        $this->assertFalse(TableNames::isOwn('a_posts`', 'a_'));
        $this->assertFalse(TableNames::isOwn('', ''));
    }
}
