<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI).
namespace Dosya\Backup\Restore;

use Dosya\Backup\Support\Fs;
use Dosya\Backup\Support\WebDeny;

/**
 * Where restores keep the files of a backup until all of them are there. It lies in wp-content, so that the last step is
 * a rename, and with that inside the web root: every restore gets a folder nobody can guess, below files that tell web
 * servers to serve nothing here. FileRestorer adds that no file in it has a name a server would run.
 */
final class Staging
{
    private const KEEP = 86400;
    private string $root;

    public function __construct(string $contentDir)
    {
        $this->root = rtrim($contentDir, '/') . '/dosya-restore-staging';
    }

    public static function newName(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function open(): void
    {
        Fs::ensureDir($this->root);
        WebDeny::write($this->root);
    }

    /** @param string $name newName(), or the backup id, which named the folder up to version 0.3.2 */
    public function dir(string $name): string
    {
        if (preg_match('/^[0-9a-f]{32}\z/', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid staging folder');
        }
        return $this->root . '/' . $name;
    }

    /** @throws \RuntimeException when something in it cannot be removed, for example files WP-CLI made as another user */
    public function remove(string $name): void
    {
        $dir = $this->dir($name);
        Fs::rrmdir($dir);
        clearstatcache();
        if (is_dir($dir)) {
            throw new \RuntimeException('Cannot remove the staging folder ' . $dir);
        }
    }

    /**
     * Removes the folders of restores nobody ended. Only ones that did not change for a day: another site can share this
     * wp-content and be restoring right now. A link is not ours, neither the root nor anything in it.
     */
    public function sweep(int $now): void
    {
        if (is_link($this->root) || !is_dir($this->root)) {
            return;
        }
        foreach (scandir($this->root) ?: [] as $name) {
            $dir = $this->root . '/' . $name;
            if (preg_match('/^[0-9a-f]{32}\z/', $name) === 1 && !is_link($dir) && is_dir($dir) && (int) filemtime($dir) < $now - self::KEEP) {
                Fs::rrmdir($dir);
            }
        }
    }
}
