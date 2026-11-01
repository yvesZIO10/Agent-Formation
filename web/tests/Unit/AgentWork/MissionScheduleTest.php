<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionSchedule;
use PHPUnit\Framework\TestCase;
final class MissionScheduleTest extends TestCase
{
    public function testMissingHourShiftsOnlyTheAffectedOccurrence(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $before = new \DateTimeImmutable('2026-03-28 02:30:00', $zone);
        $next = MissionSchedule::next($before->getTimestamp(), 86400, 'Europe/Paris', '02:30:00');
        self::assertSame('2026-03-29 03:30', (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i'));
        $after = MissionSchedule::next($next, 86400, 'Europe/Paris', '02:30:00');
        self::assertSame('2026-03-30 02:30', (new \DateTimeImmutable('@' . $after))->setTimezone($zone)->format('Y-m-d H:i'));
    }
    public function testWorkingDaysSkipTheWeekendAtTheSameClockTime(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $friday = new \DateTimeImmutable('2026-10-02 09:00:00', $zone);
        $next = MissionSchedule::next($friday->getTimestamp(), 86400, 'Europe/Paris', '09:00:00', [1, 2, 3, 4, 5]);
        self::assertSame('2026-10-05 09:00 Mon', (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i D'));
    }
    public function testRepeatedHourHasOneDailyOccurrence(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $before = new \DateTimeImmutable('2026-10-24 02:30:00', $zone);
        $next = MissionSchedule::next($before->getTimestamp(), 86400, 'Europe/Paris', '02:30:00');
        $after = MissionSchedule::next($next, 86400, 'Europe/Paris', '02:30:00');
        self::assertSame('2026-10-25 02:30', (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i'));
        self::assertSame('2026-10-26 02:30', (new \DateTimeImmutable('@' . $after))->setTimezone($zone)->format('Y-m-d H:i'));
    }

    /** Trou n°11: the next monthly or quarterly dates from a given one, in Paris. @return list<string> */
    private static function chain(string $from, int $every, int $day, int $count): array
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $at = (new \DateTimeImmutable($from, $zone))->getTimestamp();
        $dates = [];
        for ($i = 0; $i < $count; $i++) {
            $at = MissionSchedule::next($at, 86400, 'Europe/Paris', '09:00:00', null, ['every' => $every, 'day' => $day]);
            $dates[] = (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->format('Y-m-d H:i');
        }
        return $dates;
    }
    public function testTheLastDayOfEveryMonthFollowsTheMonthIncludingALeapFebruary(): void
    {
        self::assertSame(['2028-01-31 09:00', '2028-02-29 09:00', '2028-03-31 09:00', '2028-04-30 09:00'], self::chain('2027-12-31 09:00', 1, 0, 4));
    }
    public function testAMonthlyDayKeepsItsClockTimeAcrossDaylightSaving(): void
    {
        self::assertSame(['2026-03-05 09:00', '2026-04-05 09:00', '2026-10-05 09:00'], [...self::chain('2026-02-05 09:00', 1, 5, 2), self::chain('2026-09-05 09:00', 1, 5, 1)[0]]);
    }
    public function testAQuarterIsACalendarOneAndItsLastDayClosesIt(): void
    {
        self::assertSame(['2027-01-05 09:00', '2027-04-05 09:00', '2027-07-05 09:00'], self::chain('2026-11-20 09:00', 3, 5, 3));
        self::assertSame(['2026-12-31 09:00', '2027-03-31 09:00', '2027-06-30 09:00'], self::chain('2026-11-20 09:00', 3, 0, 3));
    }
    /** 27/10: « Resume » reads the rhythm the routine keeps; a monthly one went to the next day. */
    public function testTheFollowingRunKeepsAMonthlyRhythm(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $trigger = ['interval_seconds' => 86400, 'timezone' => 'Europe/Paris', 'wall_time' => '09:00:00', 'month' => ['every' => 1, 'day' => 0]];
        $at = MissionSchedule::following($trigger, (new \DateTimeImmutable('2026-10-31 09:00', $zone))->getTimestamp());
        self::assertSame('2026-11-30 09:00', (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->format('Y-m-d H:i'));
    }
    public function testTheFirstMonthlyRunCanBeLaterThisMonth(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $now = new \DateTimeImmutable('2026-10-03 10:00', $zone);
        $at = MissionSchedule::monthly($now, ['every' => 1, 'day' => 5], '09:00:00', $zone, false);
        self::assertSame('2026-10-05 09:00', (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->format('Y-m-d H:i'));
    }
}
