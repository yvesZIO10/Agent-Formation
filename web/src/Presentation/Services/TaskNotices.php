<?php

declare(strict_types=1);

namespace Presentation\Services;

use DateTimeInterface;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;

/**
 * Tells a task's assignee, in the bell and by e-mail, in their own language (trou n°8):
 * when someone else hands them the task, and when its reminder or due date comes.
 * A failure to send is logged, never the caller's.
 */
class TaskNotices
{
    public function __construct(
        private Notifications $notifications,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
        private LocaleTranslator $locales,
    ) {
    }

    public function assigned(WorkFolderTaskEntity $task, UserEntity $giver): void
    {
        $assignee = $task->getAssignee();
        if ($assignee === null || $assignee->getId()->equals($giver->getId())) {
            return;
        }

        $this->tell($task, $assignee, 'task', fn (): string => __(':name gave you the task “:title”', [
            ':name' => trim($giver->getFirstName()->value . ' ' . $giver->getLastName()->value),
            ':title' => $task->getTitle(),
        ]));
    }

    /**
     * A process gives a task (trou n°13): the person is told even when they launched the process,
     * since the process, not they, gives it at its turn, often days later (27/10).
     */
    public function fromProcess(WorkFolderTaskEntity $task, string $process): void
    {
        $assignee = $task->getAssignee();
        if ($assignee === null) {
            return;
        }

        $line = fn (): string => __('The process “:process” gives you the task “:title”', [
            ':process' => $process,
            ':title' => $task->getTitle(),
        ]);
        $this->tell($task, $assignee, 'task', $line);
    }

    public function remind(WorkFolderTaskEntity $task): void
    {
        $assignee = $task->getAssignee();
        if ($assignee === null) {
            return;
        }

        $line = fn (): string => __('Reminder: “:title”', [':title' => $task->getTitle()]);
        $this->tell($task, $assignee, 'task_reminder', $line);
    }

    /** @param callable():string $line */
    private function tell(WorkFolderTaskEntity $task, UserEntity $person, string $kind, callable $line): void
    {
        $due = $this->locales->within($person->getLanguage()->value, fn (): ?string => self::due($task->getDueAt()));
        $this->notice($person, $task->getFolder(), $kind, $line, $due);
    }

    /**
     * A line about a folder, in the bell and by e-mail, in the person's language: a task's,
     * or a process's « Notify » block (trou n°13).
     *
     * @param callable():string $line
     */
    public function notice(
        UserEntity $person,
        WorkFolderEntity $folder,
        string $kind,
        callable $line,
        ?string $due = null,
    ): void {
        $locale = $person->getLanguage()->value;
        $path = '/app/work-folders/' . $folder->getId();
        $text = $this->locales->within($locale, $line);
        $body = trim($folder->getName() . ($due !== null ? ' · ' . $due : ''));

        $workspaceId = (string) $folder->getWorkspace()->getId();
        $this->notifications->notify((string) $person->getId(), $workspaceId, $kind, $text, $path, $body);

        try {
            $this->email->sendTemplate($person->requireContactEmail()->value, '@emails/task-notice.twig', [
                'locale' => $locale,
                'line' => $text,
                'folder' => $folder->getName(),
                'due' => $due,
                'url' => $this->urls->forPath($path),
            ]);
        } catch (\Throwable $error) {
            error_log('task e-mail: ' . $error->getMessage());
        }
    }

    private static function due(?DateTimeInterface $dueAt): ?string
    {
        return $dueAt === null ? null : __('Due :date', [':date' => $dueAt->format('d/m/Y')]);
    }
}
