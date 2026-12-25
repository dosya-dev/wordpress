<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI).
namespace Dosya\Backup\Db;

use Dosya\Backup\Archive\Manifest;

/**
 * The table and view names a restore may create, replace or drop: only this
 * install's own, under its base prefix. A backup archive is untrusted input;
 * on a shared database (two installs, prefixes a_ and b_) a manifest naming
 * b_posts would otherwise have the swap rename over, and the cleanup drop,
 * another install's tables.
 *
 * Checked once from RestorePlan::build(), so the admin sees the refusal when
 * the restore is requested, and again in DbImporter::plan(), the one entry to
 * every statement the importer runs, so nothing destructive follows a name
 * that slipped past the request.
 */
final class TableNames
{
    /** MySQL's identifier limit. */
    public const MAX_LENGTH = 64;
    private const SHAPE = '/^[A-Za-z0-9_]+$/';

    /** A plain identifier (letters, digits, underscore, at most 64 bytes) that starts with $prefix, byte for byte, and goes on past it. */
    public static function isOwn(string $name, string $prefix): bool
    {
        return self::isPlain($name) && strlen($name) > strlen($prefix) && strncmp($name, $prefix, strlen($prefix)) === 0;
    }

    public static function isPlain(string $name): bool
    {
        return $name !== '' && strlen($name) <= self::MAX_LENGTH && preg_match(self::SHAPE, $name) === 1;
    }

    /**
     * Refuses a manifest table or view name unless it maps onto this install's
     * prefix. $manifestName is the name in the archive, $newName what the
     * restore would write it as (after the old -> new prefix mapping). A name
     * the mapping did not touch keeps whatever prefix the archive gave it,
     * which is the report's case: a_ restores an archive that names b_posts.
     */
    public static function assertOwn(string $manifestName, string $newName, string $prefix, string $what = 'table'): void
    {
        if (!self::isPlain($manifestName) || !self::isPlain($newName)) {
            throw new DbException(sprintf(
                'The backup names a %s with an invalid name (%s). The restore was stopped before anything changed.',
                $what,
                self::show($manifestName)
            ));
        }
        if (!self::isOwn($newName, $prefix)) {
            throw new DbException(sprintf(
                'The backup names the %s %s, which does not belong to this site (table prefix %s). The restore was stopped before anything changed.',
                $what,
                self::show($manifestName),
                self::show($prefix)
            ));
        }
    }

    /**
     * Every table and view the archive would restore, and every staging name
     * derived from them, checked before a restore touches the database.
     * Multisite tables (wp_2_posts) share the base prefix and pass; a table of
     * another prefix on the same server does not, whatever the archive's own
     * prefix claims to be.
     */
    public static function assertRestorable(Manifest $m, string $oldPrefix, string $newPrefix): void
    {
        foreach (array_keys($m->tables) as $old) {
            $new = DbImporter::mapName((string) $old, $oldPrefix, $newPrefix);
            self::assertOwn((string) $old, $new, $newPrefix, 'table');
            foreach ([DbImporter::shadowName($new), DbImporter::oldName($new)] as $derived) {
                if (!self::isPlain($derived)) {
                    throw new DbException('The backup names a table whose staging name is invalid (' . self::show((string) $old) . ').');
                }
            }
        }
        foreach (array_keys($m->views) as $view) {
            self::assertOwn((string) $view, DbImporter::mapName((string) $view, $oldPrefix, $newPrefix), $newPrefix, 'view');
        }
    }

    /** A name from the archive or the database, quoted for a message. */
    public static function show(string $s): string
    {
        $s = preg_replace('/[^\x20-\x7e]/', '?', $s) ?? '';
        return '"' . (strlen($s) > 80 ? substr($s, 0, 77) . '...' : $s) . '"';
    }
}
