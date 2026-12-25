<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationScheduleEntity;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the creators asked the agent to say or to do later (the tool `schedule`). When, is kept as they said it, at their
 * hour; the moment of the next time is worked out from it. The worker looks for what is due
 * (ConversationTurns::sweepSchedules).
 */
class Schedules
{
    /** For one creator in one company: each task is paid every time. */
    public const MOST = 20;
    public const TEXT_MAX = 2000;

    /** Days looked at for the next time: a rule of twelve months falls in the second year at the latest. */
    private const AHEAD = 800;

    private const FIELDS = ['date', 'time', 'every', 'interval', 'days', 'until'];
    private const WEEK = [1 => 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<ConversationScheduleEntity> What is planned for this creator, over all their threads, the next first. */
    public function of(WorkspaceEntity $workspace, UserEntity $user): array
    {
        return $this->em->getRepository(ConversationScheduleEntity::class)->findBy(['workspace' => $workspace, 'user' => $user], ['nextAt' => 'ASC', 'id.value' => 'ASC']);
    }

    /** One of theirs, or null. */
    public function find(WorkspaceEntity $workspace, UserEntity $user, string $id): ?ConversationScheduleEntity
    {
        return array_find($this->of($workspace, $user), static fn(ConversationScheduleEntity $s): bool => (string) $s->getId() === $id);
    }

    /**
     * What was asked, checked, and with what it does not say taken from what it changes. The rest of this class trusts it.
     *
     * @param array<string,mixed> $asked As the model wrote it.
     * @return array{kind:string,text:string,rule:array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string},next:DateTimeImmutable}
     */
    public function read(array $asked, ?ConversationScheduleEntity $before, string $timezone, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $there = $now->setTimezone(new DateTimeZone($timezone));
        $asked = array_filter($asked, static fn(mixed $v): bool => $v !== null && $v !== '' && $v !== []);
        $kind = $asked['kind'] ?? $before?->getKind();
        $text = trim(is_string($asked['text'] ?? null) ? $asked['text'] : (string) $before?->getText());
        if (!in_array($kind, [ConversationScheduleEntity::REMINDER, ConversationScheduleEntity::TASK], true) || $text === '' || mb_strlen($text) > self::TEXT_MAX) {
            throw new RuntimeException('Il faut `kind` (reminder ou task) et `text`, en ' . self::TEXT_MAX . ' caractères au plus.');
        }
        // 0 is no delay: some models fill every field.
        if (is_int($asked['in_minutes'] ?? null) && $asked['in_minutes'] > 0) {
            // Rounded up to the minute: « dans 10 minutes » never comes before.
            $at = $there->modify('+' . ($asked['in_minutes'] + ((int) $there->format('s') > 0 ? 1 : 0)) . ' minutes');
            $rule = ['date' => $at->format('Y-m-d'), 'time' => $at->format('H:i'), 'every' => null];
        } else {
            // Another rhythm: the days of the one before are not its own.
            $rule = array_intersect_key($asked, array_flip(self::FIELDS)) + array_diff_key($before?->getRule() ?? [], isset($asked['every']) ? ['days' => 1] : []);
        }
        $rule += ['date' => $there->format('Y-m-d'), 'time' => null, 'every' => null, 'interval' => 1, 'days' => [], 'until' => null];
        $days = is_array($rule['days']) ? array_values(array_unique(array_filter($rule['days'], 'is_int'))) : [];
        sort($days);
        if ($rule['every'] === 'day' && $days !== []) {
            $rule['every'] = 'week';
        }
        $most = $rule['every'] === 'week' ? 7 : 31;
        if ($rule['every'] === 'week' && $days === []) {
            $days = [(int) self::day($rule['date'], $timezone)->format('N')];
        } elseif ($rule['every'] === 'month' && $days === []) {
            $days = [(int) self::day($rule['date'], $timezone)->format('j')];
        }
        if (
            !is_string($rule['time']) || preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $rule['time']) !== 1
            || !in_array($rule['every'], [null, 'day', 'week', 'month'], true)
            || !is_int($rule['interval']) || $rule['interval'] < 1 || $rule['interval'] > 12
            || array_any($days, static fn(int $d): bool => $d < 1 || $d > $most)
        ) {
            throw new RuntimeException('Il faut une heure `time` comme 09:00 (ou `in_minutes`), `every` parmi day, week et month, `interval` de 1 à 12, et `days` de 1 à 7 pour une semaine, de 1 à 31 pour un mois.');
        }
        $rule = [
            'date' => self::day($rule['date'], $timezone)->format('Y-m-d'),
            'time' => $rule['time'],
            'every' => $rule['every'],
            'interval' => $rule['every'] === null ? 1 : $rule['interval'],
            'days' => in_array($rule['every'], ['week', 'month'], true) ? $days : [],
            'until' => $rule['every'] === null || $rule['until'] === null ? null : self::day($rule['until'], $timezone)->format('Y-m-d'),
        ];
        $next = self::next($rule, $timezone, $now) ?? throw new RuntimeException(sprintf(
            'Ce moment est déjà passé : il est %s, le %s, chez le créateur.',
            $there->format('H:i'),
            $there->format('Y-m-d'),
        ));

        return ['kind' => $kind, 'text' => $text, 'rule' => $rule, 'next' => $next];
    }

    /** @param array{kind:string,text:string,rule:array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string},next:DateTimeImmutable} $read */
    public function keep(ConversationEntity $conversation, UserEntity $user, array $read, string $timezone, ?ConversationScheduleEntity $before): ConversationScheduleEntity
    {
        if ($before === null && count($this->of($conversation->getWorkspace(), $user)) >= self::MOST) {
            throw new RuntimeException('Le créateur a déjà ' . self::MOST . ' rappels et tâches programmés : il faut en supprimer un avant.');
        }
        $schedule = $before ?? new ConversationScheduleEntity($conversation, $user);
        $schedule->plan($read['kind'], $read['text'], $read['rule'], $timezone, $read['next']);
        $this->em->persist($schedule);
        $this->em->flush();

        return $schedule;
    }

    public function drop(ConversationScheduleEntity $schedule): void
    {
        $this->em->remove($schedule);
        $this->em->flush();
    }

    /**
     * A task waits while the agents are stopped, a reminder does not need them.
     *
     * @param bool $stopped On the whole platform.
     * @return list<string> The ids of what is due.
     */
    public function due(bool $stopped = false): array
    {
        return array_map(strval(...), $this->em->getConnection()->fetchFirstColumn(
            'SELECT BIN_TO_UUID(s.id) FROM conversation_schedule s JOIN workspace w ON w.id = s.workspace_id WHERE s.next_at <= NOW()'
                . ' AND (s.kind = ? OR (w.agent_stopped_at IS NULL AND ? = 0)) ORDER BY s.next_at LIMIT 20',
            [ConversationScheduleEntity::REMINDER, $stopped ? 1 : 0],
        ));
    }

    /**
     * Takes one that is due, for this process alone, and moves it to its next time; over, it goes. The caller says or does
     * what it is for in the same transaction: both are done, or neither. What was missed while nothing ran is done once.
     */
    public function claim(ConversationScheduleEntity $schedule, bool $over = false): bool
    {
        $rule = $schedule->getRule();
        $next = $over || $rule['every'] === null ? null : self::next($rule, $schedule->getTimezone(), new DateTimeImmutable());
        [$id, $was] = [$schedule->getId()->getValue()->getBytes(), $schedule->getNextAt()->format('Y-m-d H:i:s')];

        return ($next === null
            ? $this->em->getConnection()->executeStatement('DELETE FROM conversation_schedule WHERE id = ? AND next_at = ?', [$id, $was], [ParameterType::BINARY])
            : $this->em->getConnection()->executeStatement(
                'UPDATE conversation_schedule SET next_at = ? WHERE id = ? AND next_at = ?',
                [$next->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $id, $was],
                [ParameterType::STRING, ParameterType::BINARY],
            )) === 1;
    }

    /**
     * The first moment of a rule after another one. Null: there is none left.
     *
     * @param array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string} $rule
     */
    public static function next(array $rule, string $timezone, DateTimeImmutable $after): ?DateTimeImmutable
    {
        $first = self::day($rule['date'], $timezone);
        $until = $rule['until'] === null ? null : self::day($rule['until'], $timezone);
        [$hour, $minute] = array_map(intval(...), explode(':', $rule['time']));
        $start = $rule['every'] === null ? $first : max($first, $after->setTimezone(new DateTimeZone($timezone))->setTime(0, 0));
        for ($i = 0; $i < ($rule['every'] === null ? 1 : self::AHEAD); $i++) {
            $day = $start->modify("+$i days");
            if ($until !== null && $day > $until) {
                return null;
            }
            $at = $day->setTime($hour, $minute);
            if ($at > $after && self::falls($rule, $first, $day)) {
                return $at;
            }
        }

        return null;
    }

    /** @param array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string} $rule */
    private static function falls(array $rule, DateTimeImmutable $first, DateTimeImmutable $day): bool
    {
        $since = match ($rule['every']) {
            null => 0,
            'day' => (int) $first->diff($day)->days,
            'week' => intdiv((int) $first->modify('monday this week')->diff($day)->days, 7),
            default => ((int) $day->format('Y') - (int) $first->format('Y')) * 12 + (int) $day->format('n') - (int) $first->format('n'),
        };

        return $since % $rule['interval'] === 0 && match ($rule['every']) {
            'week' => in_array((int) $day->format('N'), $rule['days'], true),
            // A month too short for the day asked ends on its last one.
            'month' => array_any($rule['days'], static fn(int $d): bool => (int) $day->format('j') === min($d, (int) $day->format('t'))),
            default => true,
        };
    }

    /**
     * The rule, as the creator would say it.
     *
     * @param array{date:string,time:string,every:?string,interval:int,days:list<int>,until:?string} $rule
     */
    public static function inWords(array $rule, string $timezone): string
    {
        $first = self::day($rule['date'], $timezone);
        $n = $rule['interval'];
        $list = static fn(array $names): string => count($names) < 2 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)) . ' et ' . array_last($names);
        $weekdays = array_map(static fn(int $d): string => self::WEEK[$d], $rule['every'] === 'week' ? $rule['days'] : []);
        $dates = array_map(static fn(int $d): string => match ($d) {
            1 => 'le 1er',
            31 => 'le dernier jour',
            default => "le $d",
        }, $rule['every'] === 'month' ? $rule['days'] : []);
        $said = match (true) {
            $rule['every'] === null => 'le ' . ConversationContext::date($first),
            $rule['every'] === 'day' => $n === 1 ? 'chaque jour' : "tous les $n jours",
            $rule['every'] === 'week' && $n === 1 => $rule['days'] === [1, 2, 3, 4, 5] ? 'du lundi au vendredi' : 'chaque ' . $list($weekdays),
            $rule['every'] === 'week' => "toutes les $n semaines, " . $list(array_map(static fn(string $d): string => "le $d", $weekdays)),
            default => match ($n) {
                1 => 'chaque mois, ',
                12 => 'chaque année, en ' . ConversationContext::MONTHS[(int) $first->format('n') - 1] . ', ',
                default => "tous les $n mois, ",
            } . $list($dates),
        };

        return $said . ' à ' . $rule['time'] . ($rule['until'] === null ? '' : ', jusqu\'au ' . ConversationContext::date(self::day($rule['until'], $timezone)));
    }

    /** A moment, as the creator would say it. */
    public static function moment(DateTimeInterface $at, string $timezone): string
    {
        $there = DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone($timezone));

        return ConversationContext::date($there) . ' à ' . $there->format('H:i');
    }

    /** @return array<string,mixed> For the page « En cours », and for the tool. */
    public static function view(ConversationScheduleEntity $schedule): array
    {
        return [
            'id' => (string) $schedule->getId(),
            'conversation_id' => (string) $schedule->getConversation()->getId(),
            'conversation' => $schedule->getConversation()->getTitle(),
            'kind' => $schedule->getKind(),
            'text' => $schedule->getText(),
            'when' => self::inWords($schedule->getRule(), $schedule->getTimezone()),
            'repeats' => $schedule->getRule()['every'] !== null,
            'next' => self::moment($schedule->getNextAt(), $schedule->getTimezone()),
        ];
    }

    private static function day(mixed $date, string $timezone): DateTimeImmutable
    {
        $day = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone($timezone)) : false;
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new RuntimeException('Une date s\'écrit AAAA-MM-JJ, et doit exister.');
        }

        return $day;
    }
}
