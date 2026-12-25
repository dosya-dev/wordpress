<?php
namespace Dosya\Backup\Wp\Admin;

use Dosya\Backup\Archive\FileSource;
use Dosya\Backup\Archive\FormatException;
use Dosya\Backup\Archive\Manifest;
use Dosya\Backup\Archive\VolumeReader;
use Dosya\Backup\Jobs\LocalStore;
use Dosya\Backup\Support\Fs;

/** Receives a downloaded backup folder back, one small chunk at a time, so upload_max_filesize never matters. */
final class ChunkUpload
{
    private const NAME_RE = '/^(manifest\.json\.gz|manifest\.public\.json|v\d{4,9}\.dosya)\z/';
    private const MAX_FILE = 1099511627776;
    private LocalStore $store;

    public function __construct(LocalStore $store)
    {
        $this->store = $store;
    }

    /** @return array{next:int} */
    public function receive(string $uploadId, string $name, int $offset, int $total, string $chunkPath): array
    {
        if (preg_match(self::NAME_RE, $name) !== 1) {
            throw new \InvalidArgumentException('Unexpected file name: only manifest.json.gz and vNNNN.dosya files belong to a backup.');
        }
        if ($total < 0 || $total > self::MAX_FILE) {
            throw new \InvalidArgumentException('Invalid file size.');
        }
        $this->store->ensure();
        $dir = $this->store->incomingDir($uploadId);
        Fs::ensureDir($dir);
        $path = $dir . '/' . $name;
        clearstatcache(true, $path);
        $have = is_file($path) ? (int) filesize($path) : 0;
        if ($offset !== $have) {
            return ['next' => $have];
        }
        $data = file_get_contents($chunkPath);
        if ($data === false) {
            throw new \RuntimeException('The uploaded chunk could not be read.');
        }
        if ($have + strlen($data) > $total) {
            throw new \InvalidArgumentException('Chunk goes past the end of the file.');
        }
        if (file_put_contents($path, $data, FILE_APPEND) !== strlen($data)) {
            throw new \RuntimeException('Write failed (disk full?)');
        }
        return ['next' => $have + strlen($data)];
    }

    /** @throws MissingBaseException when an earlier backup is needed first: what was uploaded stays, so the same files need not be sent again */
    public function finish(string $uploadId): string
    {
        $dir = $this->store->incomingDir($uploadId);
        try {
            return $this->import($dir);
        } catch (MissingBaseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Fs::rrmdir($dir);
            throw $e;
        }
    }

    private function import(string $dir): string
    {
        $m = Manifest::loadGz($dir . '/manifest.json.gz');
        $id = (string) ($m->meta['backup_id'] ?? '');
        $target = $this->store->backupDir($id);
        clearstatcache();
        foreach ($m->meta['volumes'] as $v) {
            $p = sprintf('%s/v%04d.dosya', $dir, (int) $v['v']);
            if (!is_file($p) || filesize($p) !== (int) $v['size']) {
                throw new \RuntimeException(sprintf('Volume %d is missing or incomplete.', (int) $v['v']));
            }
            if (!hash_equals((string) $v['sha256'], (string) hash_file('sha256', $p))) {
                throw new \RuntimeException(sprintf('Volume %d is damaged (checksum mismatch).', (int) $v['v']));
            }
            (new VolumeReader(new FileSource($p)))->index();
        }
        $this->requireEarlierBackups($m);
        $stored = $this->storedView($id);
        if ($stored !== null) {
            $this->repair($m, $stored, $dir);
        } else {
            // an import that was cut off before its last file: the folder is of no use to anyone
            Fs::rrmdir($target);
            try {
                Fs::ensureDir($target . '/volumes');
                foreach ($m->meta['volumes'] as $v) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move inside the backup store
                    if (!rename(sprintf('%s/v%04d.dosya', $dir, (int) $v['v']), $this->store->volumePath($id, (int) $v['v']))) {
                        throw new \RuntimeException('Could not move the uploaded backup into place.');
                    }
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move inside the backup store
                if (!rename($dir . '/manifest.json.gz', $this->store->manifestPath($id))) {
                    throw new \RuntimeException('Could not move the uploaded backup into place.');
                }
                $this->store->writePublicManifest($id, $m);
            } catch (\Throwable $e) {
                Fs::rrmdir($target);
                throw $e;
            }
        }
        if (!is_file($this->store->localMetaPath($id))) {
            $this->store->writeLocalMeta($id, '', (string) ($m->meta['site']['home'] ?? ''), true);
        }
        Fs::rrmdir($dir);
        return $id;
    }

    /**
     * An incremental reads volumes of earlier backups. Each of them has to be here, as part of a complete backup and with
     * the size the manifest names (the first manifests did not name it: then the one the earlier backup itself names).
     */
    private function requireEarlierBackups(Manifest $m): void
    {
        $named = [];
        foreach ((array) ($m->meta['ref_volumes'] ?? []) as $v) {
            if (is_array($v) && is_string($v['b'] ?? null) && isset($v['v'], $v['size'])) {
                $named[$v['b'] . ':' . (int) $v['v']] = (int) $v['size'];
            }
        }
        $earlier = [];
        foreach ($m->publicView()['refs'] as $r) {
            $b = (string) $r['b'];
            $earlier[$b] = $earlier[$b] ?? $this->storedSizes($b);
            if ($earlier[$b] === null) {
                throw new MissingBaseException(sprintf('This backup builds on the earlier backup %s. Upload that one first.', $b)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, the id is 32 hex digits; the page puts it in as text
            }
            $size = $named[$b . ':' . $r['v']] ?? $earlier[$b][$r['v']] ?? null;
            $p = $this->store->volumePath($b, $r['v']);
            if ($size === null || is_link($p) || !is_file($p) || filesize($p) !== $size) {
                throw new MissingBaseException(sprintf('This backup builds on the earlier backup %s, which is damaged on this site. Upload that one again first.', $b)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, the id is 32 hex digits; the page puts it in as text
            }
        }
    }

    /** @return array<int,int>|null volume number => size, or null when the backup is not here or not complete */
    private function storedSizes(string $id): ?array
    {
        $pub = $this->storedView($id);
        if ($pub === null) {
            return null;
        }
        $out = [];
        foreach ($pub['volumes'] as $v) {
            if (is_array($v) && isset($v['v'], $v['size'])) {
                $out[(int) $v['v']] = (int) $v['size'];
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function storedView(string $id): ?array
    {
        $p = $this->store->publicManifestPath($id);
        $pub = is_readable($p) ? json_decode((string) file_get_contents($p), true) : null;
        return is_array($pub) && ($pub['backup_id'] ?? null) === $id && is_array($pub['volumes'] ?? null) ? $pub : null;
    }

    /** The backup is on this site already. Volumes that were lost or damaged there are replaced by the uploaded ones, which were just checked. */
    private function repair(Manifest $m, array $stored, string $dir): void
    {
        $id = (string) $m->meta['backup_id'];
        $hashes = function (array $volumes): array { return array_column($volumes, 'sha256', 'v'); };
        if ($hashes($stored['volumes']) !== $hashes($m->meta['volumes'])) {
            throw new \RuntimeException('This site already has another backup with the same id.');
        }
        foreach ($m->meta['volumes'] as $v) {
            $to = $this->store->volumePath($id, (int) $v['v']);
            if (!is_link($to) && is_file($to) && filesize($to) === (int) $v['size'] && hash_equals((string) $v['sha256'], (string) hash_file('sha256', $to))) {
                continue;
            }
            Fs::ensureDir(dirname($to));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move inside the backup store
            if (!rename(sprintf('%s/v%04d.dosya', $dir, (int) $v['v']), $to)) {
                throw new \RuntimeException('Could not move the uploaded backup into place.');
            }
        }
        try {
            $this->store->load($id);
        } catch (FormatException $e) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move inside the backup store
            if (!rename($dir . '/manifest.json.gz', $this->store->manifestPath($id))) {
                throw new \RuntimeException('Could not move the uploaded backup into place.');
            }
        }
    }
}
