<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Application\MediaPlayback;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\WorkStatus;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Notifications\Notifications;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

/**
 * What the agent has for a creator who is not looking at the thread: a line in their bell, and an e-mail when they could
 * not expect it, or waited long enough to have left. Sent in the scope of the company of the thread, which pays it.
 */
class AgentAlerts
{
    /** Seconds after which a creator who asked for something has gone to do something else. */
    private const LONG = 180;

    private const EXCERPT = 400;

    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private ConversationTurns $turns,
        private ConversationWorks $works,
        private ConversationEvents $events,
        private Notifications $notifications,
        private EmailService $emails,
        private CanonicalPublicUrl $urls,
    ) {
    }

    /** At the hour they chose: by both, always. */
    public function remind(ConversationEntity $conversation, string $text): void
    {
        $text = self::plain($text);
        $short = mb_strimwidth($text, 0, 120, '…');
        // The text once: below its title only when the title had to cut it.
        $this->send($conversation, 'agent_reminder', 'Rappel : ' . $short, $short === $text ? '' : $text, true, true);
    }

    /** What came to a thread while its creator was not looking: they are told, once. */
    public function sweep(): void
    {
        foreach ($this->works->unseen() as $work) {
            $this->em->clear();
            $conversation = $this->scope->global(fn(): ?ConversationEntity => $this->em->find(ConversationEntity::class, new Id($work['conversation'])));
            if ($conversation !== null) {
                $this->scope->within($conversation->getWorkspace(), fn() => $this->tell($conversation, $work), $conversation->getOwner());
            }
        }
    }

    /** @param array{origin:string,status:WorkStatus,seconds:int,finished:?int} $work How it went (ConversationWorks::unseen). */
    private function tell(ConversationEntity $conversation, array $work): void
    {
        $last = array_find(
            array_reverse($this->turns->messages($conversation)),
            static fn(ConversationMessageEntity $m): bool => $m->getRole() === MessageRole::ASSISTANT && ConversationMessageEntity::words($m->getContent()) !== '',
        );
        $text = $last === null ? '' : ConversationMessageEntity::words($last->getContent());
        $card = array_first($this->turns->pendingCalls($conversation))?->getName();
        // Written by the platform since the work ended: that is the news, not how the work ended.
        $news = $work['finished'] !== null && $last?->getModel() === null && $last?->getCreatedAt()->getTimestamp() > $work['finished'];
        if (!$news && $card === null && $work['status'] === WorkStatus::DONE && $conversation->getOpenedFrom() !== null) {
            return; // A part of a request made elsewhere: its end is told there, with what came of it.
        }
        $failed = !$news && $work['status'] === WorkStatus::FAILED;
        [$kind, $what] = match (true) {
            $card === 'ask_questions' => ['agent_waiting', 'l\'agent a une question pour vous'],
            $card !== null => ['agent_waiting', 'l\'agent attend votre accord'],
            $news => ['agent_done', 'il y a du nouveau'],
            $failed => ['agent_stopped', 'le travail s\'est arrêté'],
            $work['status'] === WorkStatus::BUDGET => ['agent_stopped', 'la limite de crédits du travail est atteinte'],
            $work['status'] === WorkStatus::STOPPED => ['agent_stopped', 'l\'agent a été arrêté'],
            default => ['agent_done', 'l\'agent a terminé'],
        };
        $this->send(
            $conversation,
            $kind,
            mb_strimwidth($conversation->getTitle(), 0, 120, '…') . ' : ' . $what,
            $failed ? $this->events->problem($conversation) ?? $text : $text,
            $news || in_array($work['origin'], ['job', 'schedule'], true) || $work['seconds'] >= self::LONG,
            false,
        );
    }

    /** @param bool $asked They asked to be told: whatever they prefer for the rest. */
    private function send(ConversationEntity $conversation, string $kind, string $title, string $text, bool $mail, bool $asked): void
    {
        $user = $conversation->getOwner();
        $href = '/app/chat/' . $conversation->getId();
        $text = mb_strimwidth(self::plain($text), 0, self::EXCERPT, '…');
        $this->notifications->notify((string) $user->getId(), (string) $conversation->getWorkspace()->getId(), $kind, $title, $href, $text);
        if ($mail && ($asked || $user->getPreferences()->agentEmails)) {
            $this->emails->sendTemplate($user->getEmail()->value, '@emails/agent.twig', [
                'locale' => $user->getLanguage()->value,
                'subject' => $title,
                'body' => $text,
                'url' => $this->urls->forPath($href),
                'asked' => $asked,
            ]);
        }
    }

    private static function plain(string $markdown): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', MediaPlayback::plain($markdown)));
    }
}
