<?php

declare(strict_types=1);

namespace Learning\Application;

use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\EmailDeliveryException;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Notifications\Notifications;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * The reminders of the mandatory assignments (lot 6, palier 4, PR 4). The company sets the days, before the
 * due date and after it while the person is late, and rewrites the two e-mails with fields. Once a day the
 * cron sends each one due: once per person, course or path, due date and day, written in the history before
 * it leaves, so that nothing leaves twice. The bell says it too.
 */
class Reminders
{
    public const FIELDS = ['{prénom}', '{formation}', '{échéance}'];

    /** The texts of the two e-mails, and their longest. */
    public const TEXTS = ['subject_before' => 200, 'body_before' => 5000, 'subject_after' => 200, 'body_after' => 5000];

    /** ponytail: the hour of the server (UTC), a company's own time zone if one asks. */
    private const FROM_HOUR = 8;

    public function __construct(
        private Connection $db,
        private Assignments $assignments,
        private WorkspaceRepositoryInterface $workspaces,
        private WorkspaceScope $scope,
        private EmailService $emails,
        private Notifications $notifications,
        private CanonicalPublicUrl $urls,
    ) {
    }

    /**
     * The rule of the platform: the days provided, and the two e-mails as the super-admin wrote them (palier 7,
     * PR 3), a text left empty the one provided. A company follows each text it has not changed.
     *
     * @return array{enabled: bool, days_before: list<int>, days_after: list<int>, subject_before: string, body_before: string, subject_after: string, body_after: string}
     */
    public function defaults(): array
    {
        $set = Certificates::platform($this->db, 'reminders');
        $rule = self::provided();
        foreach (self::TEXTS as $key => $max) {
            $text = is_string($set[$key] ?? null) ? trim($set[$key]) : '';
            if ($text !== '' && mb_strlen($text) <= $max) {
                $rule[$key] = $text;
            }
        }

        return $rule;
    }

    /**
     * The two e-mails, checked: a subject and a text each, not too long.
     *
     * @param array<string,mixed> $input
     * @return array{subject_before: string, body_before: string, subject_after: string, body_after: string}
     */
    public static function texts(array $input): array
    {
        $texts = [];
        foreach (self::TEXTS as $key => $max) {
            $texts[$key] = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
            if ($texts[$key] === '' || mb_strlen($texts[$key]) > $max) {
                throw new InvalidArgumentException("Write the subject and the text of both e-mails, $max characters at most.");
            }
        }

        return $texts;
    }

    /** @return array{enabled: bool, days_before: list<int>, days_after: list<int>, subject_before: string, body_before: string, subject_after: string, body_after: string} */
    public static function provided(): array
    {
        return [
            'enabled' => true,
            'days_before' => [3, 1],
            'days_after' => [1, 7],
            'subject_before' => 'Rappel : {formation}, à terminer avant le {échéance}',
            'body_before' => "Bonjour {prénom},\n\nL'échéance de {formation} approche : elle est à terminer avant le {échéance} inclus.\n\nVous pouvez reprendre là où vous en étiez.",
            'subject_after' => 'En retard : {formation}',
            'body_after' => "Bonjour {prénom},\n\nL'échéance de {formation} était le {échéance}. Il est encore temps de la terminer.",
        ];
    }

    /** @return array{enabled: bool, days_before: list<int>, days_after: list<int>, subject_before: string, body_before: string, subject_after: string, body_after: string} */
    public function rule(WorkspaceEntity $workspace): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM reminder_rule WHERE workspace_id = ?', [self::bytes($workspace)], [ParameterType::BINARY]);
        $defaults = $this->defaults();
        if ($row === false) {
            return $defaults;
        }

        // A text empty in the table: not changed by the company, the platform's.
        return [
            'enabled' => (bool) $row['enabled'],
            'days_before' => json_decode($row['days_before'], true),
            'days_after' => json_decode($row['days_after'], true),
            'subject_before' => $row['subject_before'] ?? $defaults['subject_before'],
            'body_before' => $row['body_before'] ?? $defaults['body_before'],
            'subject_after' => $row['subject_after'] ?? $defaults['subject_after'],
            'body_after' => $row['body_after'] ?? $defaults['body_after'],
        ];
    }

    /**
     * Saved, and looked at again by the next run of the cron, today included: what is already sent stays sent.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function save(WorkspaceEntity $workspace, array $input): array
    {
        $rule = $input + $this->rule($workspace);
        if (!is_bool($rule['enabled'])) {
            throw new InvalidArgumentException('Say whether the reminders are on.');
        }
        $rule['days_before'] = self::days($rule['days_before'], 0);
        $rule['days_after'] = self::days($rule['days_after'], 1);
        $rule = array_intersect_key(self::texts($rule) + $rule, self::provided());
        $this->store($workspace, $rule);

        return $rule;
    }

    /**
     * The latest sends, for who sets the reminders; or, for a lead (palier 7, PR 4), those sent to these people.
     *
     * @param list<string>|null $people user ids
     * @return list<array<string,mixed>>
     */
    public function history(WorkspaceEntity $workspace, int $limit = 100, ?array $people = null): array
    {
        if ($people === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, user_id, name, email, item_kind, title, due_on, moment, days, sent_at, failed FROM reminder_log WHERE workspace_id = ?'
                . ($people === null ? '' : ' AND user_id IN (?)') . ' ORDER BY sent_at DESC, id DESC LIMIT ' . $limit,
            $people === null ? [self::bytes($workspace)] : [self::bytes($workspace), array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $people)],
            $people === null ? [ParameterType::BINARY] : [ParameterType::BINARY, \Doctrine\DBAL\ArrayParameterType::BINARY],
        );

        return array_map(static fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'user' => $row['user_id'] === null ? null : Uuid::fromBytes($row['user_id'])->toString(),
            'name' => $row['name'],
            'email' => $row['email'],
            'kind' => $row['item_kind'],
            'title' => $row['title'],
            'due_on' => $row['due_on'],
            'moment' => $row['moment'],
            'days' => (int) $row['days'],
            'sent_at' => (int) $row['sent_at'],
            'failed' => (bool) $row['failed'],
        ], $rows);
    }

    /** The cron: once a day, from the morning on. */
    public function __invoke(CronEvent $event): void
    {
        $now = new DateTimeImmutable();
        if ((int) $now->format('G') >= self::FROM_HOUR) {
            $this->send($now);
        }
    }

    /** Every company with a mandatory assignment, not looked at yet today. */
    public function send(DateTimeImmutable $now): void
    {
        $today = $now->format('Y-m-d');
        foreach ($this->db->fetchFirstColumn('SELECT DISTINCT workspace_id FROM assignment WHERE mandatory = 1 AND due_on IS NOT NULL') as $bytes) {
            $workspace = $this->workspaces->ofId(new Id(Uuid::fromBytes($bytes)->toString()));
            $rule = $this->rule($workspace);
            $last = $this->db->fetchOne('SELECT last_run_on FROM reminder_rule WHERE workspace_id = ?', [$bytes], [ParameterType::BINARY]);
            if (!$rule['enabled'] || $last === $today) {
                continue;
            }
            $this->scope->within($workspace, fn() => $this->remind($workspace, $rule, $today));
            // Only the day is written: the texts the company has not changed keep following the platform.
            $this->db->executeStatement(
                'INSERT INTO reminder_rule (workspace_id, enabled, days_before, days_after, last_run_on, updated_at) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE last_run_on = VALUES(last_run_on)',
                [$bytes, (int) $rule['enabled'], json_encode($rule['days_before']), json_encode($rule['days_after']), $today, time()],
                [ParameterType::BINARY],
            );
        }
    }

    /** @param array<string,mixed> $rule */
    private function remind(WorkspaceEntity $workspace, array $rule, string $today): void
    {
        foreach ($this->assignments->members($workspace) as $user) {
            $email = $user->getEmail()?->value;
            if ($email === null) {
                continue;
            }
            foreach ($this->assignments->due($user) as $item) {
                if (!$item['mandatory'] || $item['completed'] || $item['due_on'] === null) {
                    continue;
                }
                $diff = (int) round((strtotime($item['due_on']) - strtotime($today)) / 86400);
                [$moment, $days] = $diff >= 0 ? ['before', $diff] : ['after', -$diff];
                if (!in_array($days, $rule["days_$moment"], true)) {
                    continue;
                }

                $name = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);
                try {
                    // Written first: the unique key is the promise that it leaves once.
                    $this->db->insert('reminder_log', [
                        'id' => $id = Uuid::uuid7()->getBytes(),
                        'workspace_id' => self::bytes($workspace),
                        'user_id' => $user->getId()->getValue()->getBytes(),
                        'name' => mb_substr($name, 0, 255),
                        'email' => $email,
                        'item_kind' => $item['kind'],
                        'item_id' => Uuid::fromString($item['id'])->getBytes(),
                        'title' => mb_substr($item['title'], 0, 255),
                        'due_on' => $item['due_on'],
                        'moment' => $moment,
                        'days' => $days,
                        'sent_at' => time(),
                        'failed' => 0,
                    ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY, 'item_id' => ParameterType::BINARY]);
                } catch (UniqueConstraintViolationException) {
                    continue;
                }

                $fields = array_combine(self::FIELDS, [$user->getFirstName()->value, $item['title'], date('d/m/Y', (int) strtotime($item['due_on']))]);
                $href = $item['kind'] === 'course' ? "/app/learn/{$item['id']}" : "/app/learn/paths/{$item['id']}";
                try {
                    $this->emails->sendTemplateOrFail($email, '@emails/reminder.twig', [
                        'locale' => $user->getLanguage()->value,
                        'subject' => strtr($rule["subject_$moment"], $fields),
                        'body' => strtr($rule["body_$moment"], $fields),
                        'path' => $item['kind'] === 'path',
                        'url' => $this->urls->forPath($href),
                    ]);
                } catch (EmailDeliveryException) {
                    $this->db->update('reminder_log', ['failed' => 1], ['id' => $id], ['id' => ParameterType::BINARY]);
                }
                $this->notifications->notify((string) $user->getId(), (string) $workspace->getId(), $moment === 'before' ? 'due_soon' : 'overdue', $item['title'], $href, $item['due_on']);
            }
        }
    }

    /**
     * Saved by the company, looked at again by the cron today. A text equal to the platform's is kept empty, to
     * follow the platform when the super-admin changes it.
     *
     * @param array<string,mixed> $rule
     */
    private function store(WorkspaceEntity $workspace, array $rule): void
    {
        $defaults = $this->defaults();
        $own = static fn(string $key): ?string => $rule[$key] === $defaults[$key] ? null : $rule[$key];
        $this->db->executeStatement(
            'INSERT INTO reminder_rule (workspace_id, enabled, days_before, days_after, subject_before, body_before, subject_after, body_after, last_run_on, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), days_before = VALUES(days_before), days_after = VALUES(days_after),
                subject_before = VALUES(subject_before), body_before = VALUES(body_before), subject_after = VALUES(subject_after),
                body_after = VALUES(body_after), last_run_on = VALUES(last_run_on), updated_at = VALUES(updated_at)',
            [self::bytes($workspace), (int) $rule['enabled'], json_encode($rule['days_before']), json_encode($rule['days_after']), $own('subject_before'), $own('body_before'), $own('subject_after'), $own('body_after'), null, time()],
            [ParameterType::BINARY],
        );
    }

    /** @return list<int> distinct days, at most five, from $min to 60, the farthest first */
    private static function days(mixed $days, int $min): array
    {
        if (!is_array($days) || count($days) > 5) {
            throw new InvalidArgumentException('Choose five days at most.');
        }
        foreach ($days as $day) {
            if (!is_int($day) || $day < $min || $day > 60) {
                throw new InvalidArgumentException("A day is a whole number from $min to 60.");
            }
        }
        $days = array_values(array_unique($days));
        rsort($days);

        return $days;
    }

    private static function bytes(WorkspaceEntity $workspace): string
    {
        return $workspace->getId()->getValue()->getBytes();
    }
}
