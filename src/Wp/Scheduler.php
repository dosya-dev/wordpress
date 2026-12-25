<?php
namespace Dosya\Backup\Wp;

use Dosya\Backup\Jobs\StepRunner;
use Dosya\Backup\Support\Budget;

final class Scheduler
{
    public const STEP = 'dosya_backup_step';
    public const SCHEDULED = 'dosya_backup_scheduled';
    public const REPAIR = 'dosya_backup_repair_keys';
    public const GROUP = 'dosya-backup';

    public static function register(): void
    {
        add_action(self::STEP, [self::class, 'runStep']);
        add_action(self::SCHEDULED, [self::class, 'runScheduled']);
        add_action(self::REPAIR, [Plugin::class, 'repairForeignKeys']);
        foreach (['action_scheduler_ensure_recurring_actions', 'update_option_timezone_string', 'update_option_gmt_offset'] as $hook) {
            add_action($hook, [self::class, 'ensure'], 10, 0);
        }
    }

    public static function kick(string $jobId, int $delay = 0): void
    {
        if (!function_exists('as_enqueue_async_action')) {
            return;
        }
        if ($delay > 0) {
            as_schedule_single_action(time() + $delay, self::STEP, [$jobId], self::GROUP);
        } else {
            as_enqueue_async_action(self::STEP, [$jobId], self::GROUP);
        }
    }

    public static function runStep(string $jobId): void
    {
        try {
            $r = Plugin::runner()->step($jobId, Budget::forRequest());
        } catch (\InvalidArgumentException $e) {
            // unknown job, for example a queued row that travelled in a migrated database
            return;
        }
        if (StepRunner::isTerminal($r['state'])) {
            Mailer::afterStep($r);
        }
        if ($r['state'] === 'busy') {
            self::kick($jobId, 30);
        } elseif (!StepRunner::isTerminal($r['state'])) {
            self::kick($jobId);
        }
    }

    /**
     * The next run is planned first: should this request die, the schedule goes on. A site nobody visited for a while runs
     * a missed backup at the first visit; when that is shortly before the next time, that one is left out.
     */
    public static function runScheduled(): void
    {
        $settings = self::sync(Settings::get());
        if ($settings['schedule'] === 'off' || self::startedWithinTheHour()) {
            return;
        }
        try {
            Plugin::startBackup('full', true, '', '');
        } catch (BusyException $e) {
            // a job is already running: this slot is skipped, the next one runs. Any other reason goes to Action Scheduler, whose log names it.
            return;
        }
    }

    private static function startedWithinTheHour(): bool
    {
        foreach (Plugin::jobs()->recent('backup', 5) as $job) {
            // only scheduled backups have no label
            if (($job['cursor']['label'] ?? '') === '' && $job['state'] !== 'failed' && $job['created_at'] > time() - HOUR_IN_SECONDS) {
                return true;
            }
        }
        return false;
    }

    /**
     * Plans the next scheduled backup, one single action at a time: the time is that of the site's clock, and a plan that
     * counts seconds from the last run moves away from it.
     *
     * @param bool $keepDue a backup whose time has come and that waits for a visitor stays due
     * @return array the settings, with the weekday a weekly plan got
     */
    public static function sync(array $settings, bool $keepDue = false): array
    {
        if (!function_exists('as_unschedule_all_actions')) {
            return $settings;
        }
        $now = time();
        $planned = self::nextRun();
        as_unschedule_all_actions(self::SCHEDULED, [], self::GROUP);
        if ($settings['schedule'] === 'off') {
            return $settings;
        }
        $time = isset($settings['time']) && is_string($settings['time']) && preg_match(SettingsSchema::TIME_RE, $settings['time']) ? $settings['time'] : '03:00';
        $tz = wp_timezone();
        if ($settings['schedule'] === 'weekly' && empty($settings['weekday'])) {
            // the day of the plan so far (a weekly one made by an earlier version), else that of the next time
            $settings['weekday'] = (int) (new \DateTimeImmutable('@' . ($planned ?? self::nextSlot($now, 'daily', $time, $tz))))->setTimezone($tz)->format('N');
            Settings::write(Settings::OPTION, $settings);
        }
        $at = $keepDue && $planned !== null && $planned <= $now ? $now : self::nextSlot($now, $settings['schedule'], $time, $tz, (int) ($settings['weekday'] ?? 0));
        as_schedule_single_action($at, self::SCHEDULED, [], self::GROUP);
        return $settings;
    }

    /**
     * The first moment after $after at which the site's clock shows $time and, for a weekly plan, the day is $weekday
     * (1 Monday to 7, 0 any).
     */
    public static function nextSlot(int $after, string $schedule, string $time, \DateTimeZone $tz, int $weekday = 0): int
    {
        $utc = new \DateTimeZone('UTC');
        $day = (new \DateTimeImmutable('@' . $after))->setTimezone($tz)->format('Y-m-d');
        for ($i = 0; $i < 9; $i++) {
            $date = new \DateTimeImmutable($day . ' 12:00', $utc);
            if ($schedule !== 'weekly' || $weekday === 0 || (int) $date->format('N') === $weekday) {
                $slot = self::moment($day, $time, $tz);
                if ($slot > $after) {
                    return $slot;
                }
            }
            $day = $date->modify('+1 day')->format('Y-m-d');
        }
        throw new \LogicException('no time for the next backup');
    }

    /** When the clock shows $time on $day. An hour the clock skips moves forward, within the day; of one that comes twice it is the first. */
    private static function moment(string $day, string $time, \DateTimeZone $tz): int
    {
        // PHP's own answer for an hour that comes twice or never depends on its version, so only the offsets are asked for
        $wall = (new \DateTimeImmutable($day . ' ' . $time, new \DateTimeZone('UTC')))->getTimestamp();
        $offset = function (int $at) use ($tz): int { return $tz->getOffset(new \DateTimeImmutable('@' . $at)); };
        $before = $offset($wall - 86400);
        $after = $offset($wall + 86400);
        foreach ([max($before, $after), min($before, $after)] as $o) {
            if ($offset($wall - $o) === $o) {
                return $wall - $o;
            }
        }
        $at = (new \DateTimeImmutable('@' . ($wall - $before)))->setTimezone($tz);
        if ($at->format('Y-m-d') !== $day) {
            // the last hour of the day is the skipped one: the last minute before it
            return $at->getTimestamp() - $at->getTimestamp() % 60 - 60 * ((int) $at->format('G') * 60 + (int) $at->format('i') + 1);
        }
        return $at->getTimestamp();
    }

    /**
     * Once a day, after an update and when the site's time zone changes: puts the plan right if it was lost, doubled or
     * made by an earlier version, or belongs to another time zone. On a multisite the main site plans for all.
     */
    public static function ensure(): void
    {
        if (!is_main_site() || !function_exists('as_get_scheduled_actions')) {
            return;
        }
        $settings = Settings::get();
        $planned = as_get_scheduled_actions(['hook' => self::SCHEDULED, 'group' => self::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 3]);
        $first = reset($planned);
        $at = self::nextRun();
        $right = $settings['schedule'] === 'off' ? $planned === [] : count($planned) === 1 && !$first->get_schedule()->is_recurring() && $at !== null
            && ($at <= time() || $at === self::nextSlot(time(), $settings['schedule'], (string) $settings['time'], wp_timezone(), (int) $settings['weekday']));
        if (!$right) {
            self::sync($settings, true);
        }
    }

    public static function nextRun(): ?int
    {
        if (!function_exists('as_next_scheduled_action')) {
            return null;
        }
        $ts = as_next_scheduled_action(self::SCHEDULED, [], self::GROUP);
        return is_int($ts) ? $ts : null;
    }
}
