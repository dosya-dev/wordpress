<?php
namespace Dosya\Backup\Tests\unit\Wp;

use Dosya\Backup\Wp\Scheduler;
use PHPUnit\Framework\TestCase;

/** When the next scheduled backup runs: at the chosen time on the site's own clock, whatever that clock does. */
final class SchedulerPlanTest extends TestCase
{
    private const FROM = '2026-12-23 12:00 UTC';
    private const UNTIL = '2028-12-31 UTC';

    private static function local(int $ts, string $tz, string $format = 'Y-m-d H:i T'): string
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($tz))->format($format);
    }

    private static function next(string $after, string $tz, string $time, string $schedule = 'daily', int $weekday = 0): string
    {
        $zone = new \DateTimeZone($tz);
        return self::local(Scheduler::nextSlot((new \DateTimeImmutable($after, $zone))->getTimestamp(), $schedule, $time, $zone, $weekday), $tz);
    }

    /** Every planned run from FROM to UNTIL, each one starting $late seconds after its time. @return int[] */
    private static function runs(string $tz, string $schedule, string $time, int $weekday = 0, int $late = 1): array
    {
        $zone = new \DateTimeZone($tz);
        $out = [];
        $until = strtotime(self::UNTIL);
        for ($t = Scheduler::nextSlot(strtotime(self::FROM), $schedule, $time, $zone, $weekday); $t < $until; $t = Scheduler::nextSlot($t + $late, $schedule, $time, $zone, $weekday)) {
            $out[] = $t;
        }
        return $out;
    }

    public function testStaysAtTheSameHourWhenTheClockChanges(): void
    {
        $this->assertSame('2027-03-28 03:00 CEST', self::next('2027-03-27 03:01', 'Europe/Berlin', '03:00'));
        $this->assertSame('2027-03-29 03:00 CEST', self::next('2027-03-28 03:01', 'Europe/Berlin', '03:00'));
        $this->assertSame('2027-10-31 03:00 CET', self::next('2027-10-30 03:01', 'Europe/Berlin', '03:00'));
        $this->assertSame('2027-03-14 03:00 EDT', self::next('2027-03-13 03:01', 'America/New_York', '03:00'));
        $this->assertSame('2027-11-07 03:00 EST', self::next('2027-11-06 03:01', 'America/New_York', '03:00'));
    }

    public function testAnHourTheClockSkipsMovesForwardAndOneThatComesTwiceRunsOnce(): void
    {
        $this->assertSame('2027-03-28 03:30 CEST', self::next('2027-03-27 02:31', 'Europe/Berlin', '02:30'));
        $this->assertSame('2027-03-29 02:30 CEST', self::next('2027-03-28 03:31', 'Europe/Berlin', '02:30'));
        $this->assertSame('2027-10-31 02:30 CEST', self::next('2027-10-30 02:31', 'Europe/Berlin', '02:30'));
        // Greenland skips the hour before midnight: the day still gets its backup
        if ((new \DateTimeZone('America/Nuuk'))->getOffset(new \DateTimeImmutable('2027-01-01')) === -7200) { // an older PHP has other rules for it
            $this->assertSame('2027-03-27 22:59 -02', self::next('2027-03-26 23:31', 'America/Nuuk', '23:30'));
            $this->assertSame('2027-03-28 23:30 -01', self::next('2027-03-27 22:59', 'America/Nuuk', '23:30'));
        }
        $second = (new \DateTimeImmutable('2027-10-31 01:10 UTC'))->getTimestamp(); // 02:10 for the second time
        $this->assertSame('2027-11-01 02:30 CET', self::local(Scheduler::nextSlot($second, 'daily', '02:30', new \DateTimeZone('Europe/Berlin')), 'Europe/Berlin'));
    }

    /** @dataProvider zones */
    public function testEveryLocalDayHasExactlyOneRun(string $tz): void
    {
        foreach (['00:00', '00:30', '02:00', '02:30', '03:00', '12:00', '23:30', '23:59'] as $time) {
            $days = array_map(function (int $t) use ($tz): string { return self::local($t, $tz, 'Y-m-d'); }, self::runs($tz, 'daily', $time));
            $this->assertSame(array_values(array_unique($days)), $days, "$tz $time: two runs on one day");
            $this->assertCount((int) (new \DateTimeImmutable($days[0]))->diff(new \DateTimeImmutable($days[count($days) - 1]))->days + 1, $days, "$tz $time: a day without a run");
        }
    }

    /** @dataProvider zones */
    public function testAWeeklyPlanKeepsItsWeekday(string $tz): void
    {
        foreach ([1, 5, 7] as $weekday) {
            foreach (['00:00', '02:30', '23:59'] as $time) {
                $prev = null;
                foreach (self::runs($tz, 'weekly', $time, $weekday) as $t) {
                    $day = new \DateTimeImmutable(self::local($t, $tz, 'Y-m-d'));
                    $this->assertSame((string) $weekday, $day->format('N'), "$tz $time");
                    $this->assertTrue($prev === null || $prev->diff($day)->days === 7, "$tz $time");
                    $prev = $day;
                }
            }
        }
    }

    public static function zones(): array
    {
        $out = [];
        foreach (['Europe/Berlin', 'America/New_York', 'Australia/Lord_Howe', 'Asia/Beirut', 'America/Nuuk', 'America/Havana', 'Africa/Cairo', '+05:30', '-09:30', 'UTC'] as $z) {
            $out[$z] = [$z];
        }
        return $out;
    }

    public function testALateRunDoesNotMoveThePlan(): void
    {
        $this->assertSame('2027-01-11 03:00 CET', self::next('2027-01-10 08:30', 'Europe/Berlin', '03:00'));
        // nobody came for three days
        $this->assertSame('2027-01-14 03:00 CET', self::next('2027-01-13 22:00', 'Europe/Berlin', '03:00'));
        $this->assertSame('2027-01-18 03:00 CET', self::next('2027-01-13 22:00', 'Europe/Berlin', '03:00', 'weekly', 1));
    }

    public function testWithoutAWeekdayAWeeklyPlanTakesTheNextTime(): void
    {
        $this->assertSame('2027-01-14 03:00 CET', self::next('2027-01-13 22:00', 'Europe/Berlin', '03:00', 'weekly'));
    }
}
