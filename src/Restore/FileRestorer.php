<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI); engine code runs outside WordPress and streams large files, which WP_Filesystem cannot do.
namespace Dosya\Backup\Restore;

use Dosya\Backup\Archive\BackupReader;
use Dosya\Backup\Archive\Format;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Archive\PathCodec;
use Dosya\Backup\Support\AppendLog;
use Dosya\Backup\Support\Budget;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Support\PathGuard;
use Dosya\Backup\Support\Text;

final class FileRestorer
{
    private string $root;
    private string $staging;
    private Manifest $m;
    private BackupReader $reader;
    /** @var callable */
    private $selects;
    /** @var callable|null */
    private $protects;
    private bool $dirModes;

    /**
     * $protects (site-relative path => bool) is RestorePlan::protects(): it is run again on the path each destination
     * really resolves to, after in-site symlinks are followed, so a link cannot carry an entry onto a protected file.
     * $dirModes gives the folders this restore creates their archived mode; off for a move to another host, where the
     * old host's folder modes may not suit the new one.
     */
    public function __construct(string $root, string $staging, Manifest $m, BackupReader $reader, callable $selects,
        ?callable $protects = null, bool $dirModes = false)
    {
        $this->root = rtrim($root, '/');
        $this->staging = rtrim($staging, '/');
        $this->m = $m;
        $this->reader = $reader;
        $this->selects = $selects;
        $this->protects = $protects;
        $this->dirModes = $dirModes;
    }

    public static function start(): array
    {
        return ['flat' => true, 'i' => 0, 'blk' => 0, 'links' => 0, 'dirs' => 0, 'done' => false, 'mi' => 0, 'links_done' => false, 'di' => 0, 'moved' => false];
    }

    /**
     * Where the file of manifest row $i waits for move(). The staging folder is inside the web root, and under its own
     * name the file could be a script or a config file the web server obeys, so it is only a number here, a thousand to
     * a folder. A cursor without the mark was begun by a version that kept the names.
     */
    private function staged(array $c, int $i, string $path): string
    {
        return empty($c['flat']) ? PathGuard::resolve($this->staging . '/f', $path)
            : $this->staging . '/' . intdiv($i, 1000) . '/' . $i . '.part';
    }

    public function fetch(array $c, Budget $b, callable $warn): array
    {
        Fs::ensureDir($this->staging);
        $links = new AppendLog($this->staging . '/links.jsonl', (int) $c['links']);
        $dirs = new AppendLog($this->staging . '/dirs.jsonl', (int) ($c['dirs'] ?? 0));
        $n = count($this->m->files);
        $progressed = false;
        while ($c['i'] < $n) {
            if ($progressed && $b->exhausted()) {
                break;
            }
            $progressed = true;
            $row = $this->m->files[$c['i']];
            $path = PathCodec::unpack($row);
            $type = (int) $row['t'];
            if (!PathGuard::isCanonical($path)) {
                // checked before the selector: the selector refuses these too, but silently
                $warn(Text::utf8('Skipped unsafe path ' . $path));
                $c['i']++;
                continue;
            }
            if (!($this->selects)($path, $type)) {
                $c['i']++;
                continue;
            }
            try {
                $dst = $this->staged($c, (int) $c['i'], $path);
            } catch (\InvalidArgumentException $e) {
                $warn(Text::utf8('Skipped unsafe path ' . $path));
                $c['i']++;
                continue;
            }
            if ($type === Format::TYPE_DIR) {
                if ($this->dirModes && !is_dir($this->root . '/' . $path)) {
                    // noted now, before move() touches the site: afterwards a new folder looks like one that was there
                    $dirs->append(PathCodec::pack($path) + ['m' => (int) ($row['m'] ?? 0)]);
                }
                $c['i']++;
                continue;
            }
            if ($type === Format::TYPE_SYMLINK) {
                $links->append(PathCodec::pack($path) + ['l' => PathCodec::pack($this->reader->readAll($row['loc']))]);
                $c['i']++;
                continue;
            }
            Fs::ensureDir(dirname($dst));
            $entry = $this->reader->entry($row['loc']);
            $offset = 0;
            for ($k = 0; $k < (int) $c['blk']; $k++) {
                $offset += (int) $entry['b'][$k][2];
            }
            clearstatcache(true, $dst);
            if ($offset > 0 && (!is_file($dst) || filesize($dst) < $offset)) {
                $c['blk'] = 0;
                $offset = 0;
            }
            $fh = fopen($dst, 'c+b');
            if ($fh === false || !ftruncate($fh, $offset) || fseek($fh, $offset) !== 0) {
                throw new \RuntimeException('Cannot write ' . $path . ' to the staging folder.');
            }
            $next = $this->reader->readEntry($row['loc'], function (string $plain) use ($fh): void {
                if (fwrite($fh, $plain) !== strlen($plain)) {
                    throw new \RuntimeException('Write failed (disk full?)');
                }
            }, (int) $c['blk'], function () use ($b): bool { return $b->exhausted(); });
            fclose($fh);
            if ($next !== -1) {
                $c['blk'] = $next;
                break;
            }
            touch($dst, (int) $row['mt']);
            $c['blk'] = 0;
            $c['i']++;
        }
        $c['links'] = $links->length();
        $c['dirs'] = $dirs->length();
        $c['done'] = $c['i'] >= $n;
        return $c;
    }

    public function move(array $c, Budget $b, callable $warn): array
    {
        if ((int) $c['mi'] === 0 && !is_dir($this->staging)) {
            // the site is still whole, and the tables of the backup over the files of today would not be
            throw new \RuntimeException('The files of the backup are gone from the staging folder, so nothing was restored. Please start the restore again.');
        }
        $rootReal = (string) realpath($this->root);
        $n = count($this->m->files);
        $progressed = false;
        while ($c['mi'] < $n) {
            if ($progressed && $b->exhausted()) {
                return $c;
            }
            $progressed = true;
            $i = (int) $c['mi'];
            $row = $this->m->files[$i];
            $c['mi']++;
            $path = PathCodec::unpack($row);
            $type = (int) $row['t'];
            if ($type === Format::TYPE_SYMLINK || !PathGuard::isCanonical($path) || !($this->selects)($path, $type)) {
                // a noncanonical path was already reported by fetch()
                continue;
            }
            try {
                $dst = PathGuard::resolve($this->root, $path);
                $src = $this->staged($c, $i, $path);
            } catch (\InvalidArgumentException $e) {
                $warn(Text::utf8('Skipped unsafe path ' . $path));
                continue;
            }
            if (!PathGuard::parentInside($dst, $rootReal)) {
                $warn(Text::utf8('Skipped ' . $path . ': its folder points outside the site.'));
                continue;
            }
            if ($this->landsOnProtected($dst, $rootReal)) {
                $warn(Text::utf8('Skipped ' . $path . ': its folder links to a protected path.'));
                continue;
            }
            if ($type === Format::TYPE_DIR) {
                if (is_link($dst) && is_dir($dst)) {
                    $warn(Text::utf8('Kept existing link ' . $path));
                    continue;
                }
                if (is_link($dst)) {
                    unlink($dst);
                }
                if ($this->fileInTheWay($dst)) {
                    $warn(Text::utf8('Skipped ' . $path . ': a file with that name exists.'));
                    continue;
                }
                Fs::ensureDir($dst);
                continue;
            }
            if (!is_file($src)) {
                // in its place already when a step died before it saved; anything else means someone emptied the staging folder
                clearstatcache(true, $dst);
                if (!is_file($dst) || filesize($dst) !== (int) $row['s']) {
                    $warn(Text::utf8('Could not restore ' . $path . ': its staged copy is gone.'));
                }
                continue;
            }
            if (is_link($dst)) {
                unlink($dst);
            }
            if (is_dir($dst)) {
                $warn(Text::utf8('Skipped ' . $path . ': a folder with that name exists.'));
                continue;
            }
            if ($this->fileInTheWay(dirname($dst))) {
                $warn(Text::utf8('Skipped ' . $path . ': a file has the name of its folder.'));
                continue;
            }
            Fs::ensureDir(dirname($dst));
            if (!rename($src, $dst)) {
                if (!copy($src, $dst)) {
                    throw new \RuntimeException('Cannot write ' . $path);
                }
                unlink($src);
            }
            chmod($dst, ((int) $row['m'] & 0777) ?: 0644);
            touch($dst, (int) $row['mt']);
        }
        if (!$c['links_done']) {
            $this->restoreLinks((int) $c['links'], $rootReal, $warn);
            $c['links_done'] = true;
        }
        return $this->restoreDirModes($c, $b, $rootReal);
    }

    public function cleanup(): void
    {
        Fs::rrmdir($this->staging);
    }

    /** Whether a file stands where $dir, or a folder above it, has to be made. */
    private function fileInTheWay(string $dir): bool
    {
        while (!file_exists($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        return !is_dir($dir);
    }

    /**
     * The selector judges the archive's spelling of a path, but an existing in-site symlink in the
     * folder chain (wp-content/uploads/alias -> ../..) can make that spelling land on wp-config.php or in the plugin's
     * folder. This re-runs the protected match on where $dst really resolves to. A path that cannot be resolved
     * inside the site counts as protected.
     */
    private function landsOnProtected(string $dst, string $rootReal): bool
    {
        if ($this->protects === null) {
            return false;
        }
        $rel = PathGuard::realRelative($dst, $rootReal);
        return $rel === null || !PathGuard::isCanonical($rel) || ($this->protects)($rel);
    }

    /**
     * The folders this restore created get the mode they had in the backup, once everything is inside them. The owner
     * keeps full access, so the site and a later restore can still work there, and no folder comes back writable for
     * everyone. A cursor from before folder modes has none noted.
     */
    private function restoreDirModes(array $c, Budget $b, string $rootReal): array
    {
        $length = (int) ($c['dirs'] ?? 0);
        $c['di'] = (int) ($c['di'] ?? 0);
        $log = $length > 0 ? new AppendLog($this->staging . '/dirs.jsonl', $length) : null;
        while ($log !== null && ($page = $log->readFrom($c['di'], 500))) {
            foreach ($page as [$row, $end]) {
                $c['di'] = $end;
                $path = PathCodec::unpack($row);
                $mode = (int) $row['m'] & 0777;
                if ($mode === 0 || !PathGuard::isCanonical($path) || !($this->selects)($path, Format::TYPE_DIR)) {
                    continue;
                }
                $dst = PathGuard::resolve($this->root, $path);
                if (!is_link($dst) && is_dir($dst) && PathGuard::parentInside($dst, $rootReal) && !$this->landsOnProtected($dst, $rootReal)) {
                    // 02000: the group bit mkdir() took over from the parent on this host stays
                    chmod($dst, ((int) fileperms($dst) & 02000) | ($mode & 0775) | 0700);
                }
                if ($b->exhausted()) {
                    return $c;
                }
            }
        }
        $c['moved'] = true;
        return $c;
    }

    private function restoreLinks(int $length, string $rootReal, callable $warn): void
    {
        if ($length === 0) {
            return;
        }
        $log = new AppendLog($this->staging . '/links.jsonl', $length);
        $pos = 0;
        $created = [];
        while ($page = $log->readFrom($pos, 500)) {
            foreach ($page as [$row, $end]) {
                $pos = $end;
                $path = PathCodec::unpack($row);
                $target = PathCodec::unpack($row['l']);
                if (!PathGuard::isCanonical($path) || !($this->selects)($path, Format::TYPE_SYMLINK)) {
                    continue;
                }
                try {
                    $link = PathGuard::resolve($this->root, $path);
                } catch (\InvalidArgumentException $e) {
                    $warn(Text::utf8('Skipped unsafe path ' . $path));
                    continue;
                }
                if (!PathGuard::parentInside($link, $rootReal) || !PathGuard::resolvesInside($link, $target, $rootReal)) {
                    $warn(Text::utf8('Skipped link ' . $path . ': it points outside the site.'));
                    continue;
                }
                if ($this->landsOnProtected($link, $rootReal)) {
                    $warn(Text::utf8('Skipped link ' . $path . ': its folder links to a protected path.'));
                    continue;
                }
                if (file_exists($link) && !is_link($link)) {
                    $warn(Text::utf8('Skipped link ' . $path . ': a file or folder with that name exists.'));
                    continue;
                }
                if (is_link($link)) {
                    unlink($link);
                }
                if (!@symlink($target, $link)) {
                    $warn(Text::utf8('Skipped link ' . $path . ': it could not be created.'));
                    continue;
                }
                $parent = realpath(dirname($link));
                if ($parent === false || !PathGuard::inside($parent, $rootReal)) {
                    unlink($link);
                    $warn(Text::utf8('Skipped link ' . $path . ': it points outside the site.'));
                    continue;
                }
                $created[$path] = $link;
            }
        }
        foreach ($created as $path => $link) {
            $real = realpath($link);
            $target = (string) readlink($link);
            if ($real !== false ? !PathGuard::inside($real, $rootReal) : !PathGuard::resolvesInside($link, $target, $rootReal)) {
                unlink($link);
                $warn(Text::utf8('Removed link ' . $path . ': it points outside the site.'));
            }
        }
    }
}
