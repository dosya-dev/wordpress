<?php
namespace Dosya\Backup\Jobs;

use Dosya\Backup\Support\Text;

/** The warnings of a job, kept in its cursor. The cursor is saved after every step, so it holds a limited number and counts the rest. */
final class Warnings
{
    public const MAX = 200;

    public static function add(array &$c, string $w): void
    {
        if (count($c['warnings']) < self::MAX) {
            $c['warnings'][] = Text::utf8($w);
        } else {
            $c['more_warnings'] = (int) ($c['more_warnings'] ?? 0) + 1;
        }
    }

    /** @return string[] */
    public static function all(array $c): array
    {
        $more = (int) ($c['more_warnings'] ?? 0);
        return $more === 0 ? $c['warnings'] : array_merge($c['warnings'], [sprintf('And %d more like these, which are not listed.', $more)]);
    }
}
