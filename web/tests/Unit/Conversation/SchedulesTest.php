<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\Schedules;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** When a reminder or a task falls, at the hour of its creator, and how it is said. */
final class SchedulesTest extends TestCase
{
    private const NOW = '2026-12-24 10:20:30';

    /**
     * @param array<string,mixed> $asked
     * @param list<string> $times The next ones, at the hour of the creator.
     * @dataProvider rules
     */
    public function testWhenItFallsAndHowItIsSaid(array $asked, string $words, array $times, string $zone = 'Africa/Abidjan'): void
    {
        $read = $this->read($asked, $zone);

        self::assertSame($words, Schedules::inWords($read['rule'], $zone));
        $found = [];
        for ($at = $read['next']; $at !== null && count($found) < count($times); $at = Schedules::next($read['rule'], $zone, $at)) {
            $found[] = $at->format('Y-m-d H:i');
        }
        self::assertSame($times, $found);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string,2:list<string>,3?:string}> */
    public static function rules(): iterable
    {
        yield 'once' => [['date' => '2027-01-01', 'time' => '09:00'], 'le vendredi 1er janvier 2027 à 09:00', ['2027-01-01 09:00']];
        yield 'once, today' => [['time' => '18:00'], 'le jeudi 24 décembre 2026 à 18:00', ['2026-12-24 18:00']];
        yield 'in ten minutes, never before' => [['in_minutes' => 10], 'le jeudi 24 décembre 2026 à 10:31', ['2026-12-24 10:31']];
        yield 'every day, already passed today' => [['time' => '08:00', 'every' => 'day'], 'chaque jour à 08:00', ['2026-12-25 08:00', '2026-12-26 08:00']];
        yield 'one day in three' => [['time' => '18:00', 'every' => 'day', 'interval' => 3], 'tous les 3 jours à 18:00', ['2026-12-24 18:00', '2026-12-27 18:00', '2026-12-30 18:00']];
        yield 'working days' => [['time' => '08:30', 'every' => 'week', 'days' => [5, 1, 2, 3, 4]], 'du lundi au vendredi à 08:30', ['2026-12-25 08:30', '2026-12-28 08:30']];
        yield 'days without a rhythm are those of the week' => [['time' => '08:30', 'every' => 'day', 'days' => [1]], 'chaque lundi à 08:30', ['2026-12-28 08:30', '2027-01-04 08:30']];
        yield 'two days a week, until' => [
            ['time' => '09:00', 'every' => 'week', 'days' => [1, 4], 'until' => '2026-12-31'],
            'chaque lundi et jeudi à 09:00, jusqu\'au jeudi 31 décembre 2026',
            ['2026-12-28 09:00', '2026-12-31 09:00'],
        ];
        yield 'one week in two, counted from its first' => [['date' => '2026-12-28', 'time' => '09:00', 'every' => 'week', 'interval' => 2], 'toutes les 2 semaines, le lundi à 09:00', ['2026-12-28 09:00', '2027-01-11 09:00']];
        yield 'the last day of a month' => [['time' => '17:00', 'every' => 'month', 'days' => [31]], 'chaque mois, le dernier jour à 17:00', ['2026-12-31 17:00', '2027-01-31 17:00', '2027-02-28 17:00', '2027-03-31 17:00']];
        yield 'a quarter, from a day to come' => [['date' => '2027-01-05', 'time' => '09:00', 'every' => 'month', 'interval' => 3], 'tous les 3 mois, le 5 à 09:00', ['2027-01-05 09:00', '2027-04-05 09:00']];
        yield 'every field filled by the model' => [
            ['id' => '', 'in_minutes' => 0, 'date' => '2026-12-28', 'time' => '09:00', 'every' => 'week', 'interval' => 1, 'days' => [1], 'until' => ''],
            'chaque lundi à 09:00',
            ['2026-12-28 09:00', '2027-01-04 09:00'],
        ];
        yield 'every year' => [['date' => '2026-03-01', 'time' => '09:00', 'every' => 'month', 'interval' => 12], 'chaque année, en mars, le 1er à 09:00', ['2027-03-01 09:00', '2028-03-01 09:00']];
        yield 'the same hour when the clocks change' => [['date' => '2027-03-27', 'time' => '09:00', 'every' => 'day'], 'chaque jour à 09:00', ['2027-03-27 09:00', '2027-03-28 09:00', '2027-03-29 09:00'], 'Europe/Paris'];
    }

    public function testTheHourIsThatOfTheCreator(): void
    {
        self::assertSame('2026-12-25 02:00', $this->read(['date' => '2026-12-24', 'time' => '21:00'], 'America/New_York')['next']->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i'));
    }

    /**
     * @param array<string,mixed> $asked
     * @dataProvider wrong
     */
    public function testWhatCannotBeKeptIsRefused(array $asked, string $said): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches($said);
        $this->read($asked, 'Africa/Abidjan');
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function wrong(): iterable
    {
        yield 'already passed' => [['date' => '2026-12-24', 'time' => '09:00'], '/déjà passé : il est 10:20, le 2026-12-24/'];
        yield 'over before it begins' => [['time' => '09:00', 'every' => 'day', 'until' => '2026-12-20'], '/déjà passé/'];
        yield 'no hour' => [['date' => '2027-01-01'], '/heure/'];
        yield 'no such hour' => [['time' => '25:00'], '/heure/'];
        yield 'no such day' => [['date' => '2027-02-30', 'time' => '09:00'], '/AAAA-MM-JJ/'];
        yield 'too often' => [['time' => '09:00', 'every' => 'hour'], '/every/'];
        yield 'no such day of the week' => [['time' => '09:00', 'every' => 'week', 'days' => [8]], '/days/'];
        yield 'nothing to say' => [['time' => '18:00', 'text' => ' '], '/text/'];
    }

    /**
     * @param array<string,mixed> $asked
     * @return array{kind:string,text:string,rule:array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string},next:DateTimeImmutable}
     */
    private function read(array $asked, string $zone): array
    {
        return new Schedules($this->createStub(EntityManagerInterface::class))
            ->read($asked + ['kind' => 'reminder', 'text' => 'Relire'], null, $zone, new DateTimeImmutable(self::NOW, new DateTimeZone('UTC')));
    }
}
