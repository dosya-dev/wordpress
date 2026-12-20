<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text and are escaped where they are displayed (JSON, WP-CLI).
namespace Dosya\Backup\Support;

final class PathGuard
{
    /**
     * The one spelling of an archive path that restore accepts: relative, "/" separated, no empty, "." or ".." segment,
     * no backslash, no NUL, no drive letter. The backup side only ever writes this form, so anything else came from a
     * crafted archive. Both the restore selector (protected paths, selected paths) and the destination resolution go
     * through this check, so a path cannot pass the protection rule in one spelling and land on a protected file in another.
     */
    public static function canonical(string $rel): string
    {
        if (!self::isCanonical($rel)) {
            throw new \InvalidArgumentException('Unsafe path in backup: ' . $rel);
        }
        return $rel;
    }

    public static function isCanonical(string $rel): bool
    {
        if ($rel === '' || strpos($rel, "\0") !== false || strpos($rel, '\\') !== false || $rel[0] === '/'
            || preg_match('#^[A-Za-z]:#', $rel) === 1) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
    }

    /**
     * Comparison key for protected-path checks. Case-insensitive filesystems (macOS, Windows) and Windows name rules
     * (trailing dots and spaces dropped, "name:stream") make several spellings open the same file, so the key folds
     * ASCII case, drops trailing dots and spaces and cuts each segment at the first ":". Only used for matching,
     * never to build a destination.
     */
    public static function foldKey(string $rel): string
    {
        $segs = explode('/', strtolower($rel));
        foreach ($segs as $i => $seg) {
            $colon = strpos($seg, ':');
            if ($colon !== false) {
                $seg = substr($seg, 0, $colon);
            }
            $segs[$i] = rtrim($seg, '. ');
        }
        return implode('/', $segs);
    }

    public static function resolve(string $root, string $rel): string
    {
        return rtrim($root, '/') . '/' . self::canonical($rel);
    }

    public static function normalize(string $abs): string
    {
        $out = [];
        foreach (explode('/', $abs) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }
        return '/' . implode('/', $out);
    }

    public static function inside(string $path, string $root): bool
    {
        $root = rtrim($root, '/');
        return $path === $root || strpos($path, $root . '/') === 0;
    }

    public static function parentInside(string $path, string $rootReal): bool
    {
        $dir = dirname($path);
        while (!file_exists($dir) && !is_link($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        $real = realpath($dir);
        return $real !== false && self::inside($real, $rootReal);
    }

    /**
     * The site-relative path that writing $path really lands on: the nearest existing ancestor goes through realpath()
     * (so in-site symlinks in the folder chain are followed) and the missing folders plus the leaf name are appended
     * as they are. The leaf is not followed: the restorer removes a leaf symlink before it writes, so it never writes
     * through one. Null when the path lands outside $rootReal, on the root itself, or under a dangling link.
     */
    public static function realRelative(string $path, string $rootReal): ?string
    {
        $tail = [basename($path)];
        $dir = dirname($path);
        while (!file_exists($dir) && !is_link($dir) && $dir !== dirname($dir)) {
            array_unshift($tail, basename($dir));
            $dir = dirname($dir);
        }
        $real = realpath($dir);
        $rootReal = rtrim($rootReal, '/');
        if ($real === false) {
            return null;
        }
        $abs = rtrim($real, '/') . '/' . implode('/', $tail);
        if (strpos($abs, $rootReal . '/') !== 0) {
            return null;
        }
        return substr($abs, strlen($rootReal) + 1);
    }

    /** Resolves $target as the kernel would (symlinks followed before "..") and checks it lands inside $rootReal. */
    public static function resolvesInside(string $linkPath, string $target, string $rootReal): bool
    {
        $dir = realpath(dirname($linkPath));
        if ($dir === false || !self::inside($dir, $rootReal)) {
            return false;
        }
        $absolute = $target !== '' && $target[0] === '/';
        $cur = $absolute ? '/' : $dir;
        $dangling = false;
        foreach (explode('/', $target) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($dangling) {
                    return false;
                }
                $cur = dirname($cur);
            } else {
                $next = rtrim($cur, '/') . '/' . $seg;
                if (file_exists($next) || is_link($next)) {
                    $real = realpath($next);
                    if ($real === false) {
                        return false;
                    }
                    $next = $real;
                } else {
                    $dangling = true;
                }
                $cur = $next;
            }
            if (!$absolute && !self::inside($cur, $rootReal)) {
                return false;
            }
        }
        return self::inside($cur, $rootReal);
    }
}
