<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Application\Tools\DelegateTool;
use Conversation\Application\Tools\ReviewTool;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Domain\ValueObjects\WorkStatus;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * The helpers of the agent. Each one is a thread of its own that no page shows, carried by the same engine as any other
 * (ConversationTurns), so a cut costs it nothing more. Its first message is its part of the work, its last answer is its
 * report. It reads the thread it helps up to the answer that called it, word for word, and what it makes belongs there.
 *
 * A reviewer is one of them, alone, which only looks and has read nothing but the words of the creator.
 *
 * The call that asked for them stays open, `delegated`, until the last one is over: its result is their reports.
 */
class SubAgents
{
    /** The calls that give work to helpers. */
    public const CALLS = [DelegateTool::NAME, ReviewTool::NAME];

    /** At once. The agent carries the first one itself, the workers the others (AGENT_WORKERS). */
    public const MOST = 5;

    /** The letters of a report the agent reads. What is longer belongs in a document. */
    private const REPORT = 30_000;

    /** The letters of the creator a reviewer reads, the last ones when there are more. */
    private const REQUEST = 20_000;

    public function __construct(
        private EntityManagerInterface $em,
        private ConversationWorks $works,
        private ConversationToolbox $toolbox,
        private ConversationEvents $events,
        private ConversationAttachments $attachments,
        #[Inject('config.dirs.root')]
        private string $root,
    ) {
    }

    /**
     * Gives each part to a helper, or the work to a reviewer, in the transaction of the caller: all of them exist, or none and the call can be run
     * again.
     *
     * @param list<array<string,mixed>> $given The results of the other calls of the same answer, so far.
     * @param bool $sandbox As for ConversationToolbox::definitions().
     * @throws RuntimeException What the agent asked cannot be given.
     */
    public function start(ConversationToolCallEntity $call, UserEntity $user, array $given, bool $sandbox): void
    {
        $reviewing = $call->getName() === ReviewTool::NAME;
        $parts = $reviewing ? $this->review($call, $sandbox) : $this->shared($call);
        $call->delegate();
        $home = $call->getConversation();
        $tools = array_diff($this->toolbox->ofHelpers($reviewing), $sandbox ? [] : [Tools\OpenInSandboxTool::NAME, Tools\LookAtFilesTool::NAME]);
        foreach ($parts as [$title, $brief, $words, $files]) {
            $text = strtr((string) file_get_contents("{$this->root}/resources/prompts/{$brief}.md"), $words + [
                '{titre}' => $title,
                '{outils}' => ($sandbox ? 'la recherche et la lecture du web, le bac à sable, ' : '') . implode(', ', $tools),
            ]);
            $helper = new ConversationEntity($home->getWorkspace(), $user, $title);
            $helper->delegateFrom($call);
            $helper->useModel($home->getModel());
            $helper->useEffort($home->getEffort());
            $this->em->persist($helper);
            $this->em->persist(new ConversationMessageEntity($helper, 1, MessageRole::USER, [
                // The results go with the answer that called it, which a reviewer does not read.
                ...($reviewing ? [] : [...$given, ['type' => 'tool_result', 'tool_use_id' => $call->getToolUseId(), 'content' => 'Les aides sont au travail.', 'is_error' => false]]),
                ...ConversationTurns::marked('travail_confie', [['type' => 'text', 'text' => $text]]),
                ...$files,
            ]));
            $this->em->flush();
            $this->works->wake($helper, $user, 'delegate');
        }
    }

    /**
     * @return list<array{0:string,1:string,2:array<string,string>,3:list<array<string,string>>}> The title of each part, its
     *     brief, what fills it, and the files that go with it.
     * @throws RuntimeException
     */
    private function shared(ConversationToolCallEntity $call): array
    {
        $tasks = array_values(array_filter(
            array_map(static fn(mixed $task): array => is_array($task) ? array_map(static fn(mixed $v): string => is_string($v) ? trim($v) : '', $task) : [], (array) ($call->getInput()['tasks'] ?? [])),
            static fn(array $task): bool => ($task['instructions'] ?? '') !== '',
        ));
        if ($tasks === [] || count($tasks) > self::MOST) {
            throw new RuntimeException(sprintf('Donne entre 1 et %d parts, chacune avec ses instructions.', self::MOST));
        }

        return array_map(static fn(array $task, int $i): array => [
            mb_strimwidth(($task['title'] ?? '') ?: $task['instructions'], 0, 120, '…'),
            'delegue',
            ['{numero}' => (string) ($i + 1), '{total}' => (string) count($tasks)],
            [],
        ], $tasks, array_keys($tasks));
    }

    /**
     * As shared(). The files of the thread go with it, those of the creator to compare with: in its sandbox, or as it reads them when it has none.
     *
     * @return list<array{0:string,1:string,2:array<string,string>,3:list<array<string,string>>}>
     * @throws RuntimeException
     */
    private function review(ConversationToolCallEntity $call, bool $sandbox): array
    {
        $what = $call->getInput()['what'] ?? null;
        if (!is_string($what) || trim($what) === '') {
            throw new RuntimeException('Dis ce qu\'il faut relire : le nom et l\'id de chaque document ou fichier.');
        }
        $home = $call->getConversation();
        $said = $this->messagesOfCreator($home);
        $before = array_filter(
            $this->em->getRepository(ConversationToolCallEntity::class)->findBy(['conversation' => $home, 'name' => ReviewTool::NAME, 'status' => ToolCallStatus::DONE]),
            static fn(ConversationToolCallEntity $c): bool => $c->getMessage()->getPosition() > (array_last($said)?->getPosition() ?? 0),
        );
        if (count($before) >= ReviewTool::MOST) {
            throw new RuntimeException('Ce travail a déjà été relu ' . ReviewTool::MOST . ' fois. Corrige ce qui reste, remets-le, et dis au créateur ce qui n\'est pas réglé.');
        }
        $files = array_values(array_filter($this->attachments->of($home), static fn(ConversationAttachmentEntity $f): bool => !$f->isInternal() && (!$sandbox || ConversationAttachments::fitsSandbox($f))));

        return [['Relecture', 'relecture', [
            '{demande}' => $this->said($home, self::REQUEST),
            '{travail}' => trim($what),
            '{fichiers}' => $files === [] ? 'aucun' : ($sandbox ? 'déjà dans ton bac à sable, ' : 'leur contenu suit, ') . implode(' ; ', array_map(
                static fn(ConversationAttachmentEntity $f): string => ($sandbox ? '`$INPUT_DIR/' . ConversationAttachments::sandboxName($f) . '` ' : '')
                    . sprintf('(« %s », %s)', $f->getName(), $f->getProducedAs() === null ? 'joint par le créateur' : 'fait par l\'agent'),
                $files,
            )),
        ], array_map(static fn(ConversationAttachmentEntity $f): array => ['type' => $sandbox ? 'container_upload' : 'look', 'attachment_id' => (string) $f->getId()], $files)]];
    }

    /** What the creator wrote in a thread, word for word: the last letters when there are more. */
    public function said(ConversationEntity $conversation, int $letters): string
    {
        $words = implode("\n\n---\n\n", array_filter(array_map(static fn(ConversationMessageEntity $m): string => trim(ConversationMessageEntity::words($m->getContent())), $this->messagesOfCreator($conversation))));

        return mb_strlen($words) > $letters ? '[…] ' . mb_substr($words, -$letters) : $words;
    }

    /** @return list<ConversationMessageEntity> */
    private function messagesOfCreator(ConversationEntity $conversation): array
    {
        return array_values(array_filter(
            $this->em->getRepository(ConversationMessageEntity::class)->findBy(['conversation' => $conversation, 'role' => MessageRole::USER], ['position' => 'ASC']),
            static fn(ConversationMessageEntity $m): bool => !$m->isToolResults(),
        ));
    }

    /** @return list<ConversationEntity> The helpers of a call, in the order of their parts. */
    public function of(ConversationToolCallEntity $call): array
    {
        return $this->em->getRepository(ConversationEntity::class)->findBy(['delegatedBy' => $call], ['id.value' => 'ASC']);
    }

    /** @return list<ConversationToolCallEntity> The calls of this thread whose helpers are not all over. */
    public function openCalls(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationToolCallEntity::class)
            ->findBy(['conversation' => $conversation, 'status' => ToolCallStatus::DELEGATED]);
    }

    /** @return list<ConversationEntity> The helpers this thread waits for, those already over included. */
    public function atWork(ConversationEntity $conversation): array
    {
        return array_merge(...array_map($this->of(...), $this->openCalls($conversation)));
    }

    /** The creator goes on: the helpers paused with the agent do too, also those that have not seen the pause yet. */
    public function resume(ConversationEntity $conversation, UserEntity $user): bool
    {
        $paused = array_filter($this->atWork($conversation), function (ConversationEntity $helper): bool {
            $work = $this->works->last($helper);

            return $work !== null && ($work['status'] === WorkStatus::PAUSED || $work['asked'] === 'pause');
        });
        foreach ($paused as $helper) {
            $this->works->wake($helper, $user, 'resume');
        }

        return $paused !== [];
    }

    /** The work of a helper of this thread that no process has taken yet. */
    public function due(ConversationEntity $conversation): ?string
    {
        return $this->works->due(array_map(static fn(ConversationEntity $h): string => $h->getId()->getValue()->getBytes(), $this->atWork($conversation)));
    }

    /** @return list<string> The calls whose helpers are all over, and that no process has closed: it died just before. */
    public function finished(): array
    {
        return $this->em->getConnection()->fetchFirstColumn(
            "SELECT BIN_TO_UUID(t.id) FROM conversation_tool_call t WHERE t.status = 'delegated' AND NOT EXISTS"
                . ' (SELECT 1 FROM conversation c JOIN conversation_work w ON w.conversation_id = c.id AND w.is_open = 1 WHERE c.delegated_by_id = t.id) LIMIT 20',
        );
    }

    /** @return ?array<string,mixed> What the helpers of a call bring back. Null: one of them is still at work. */
    public function reports(ConversationToolCallEntity $call): ?array
    {
        $reports = [];
        foreach ($this->of($call) as $helper) {
            $work = $this->works->last($helper);
            if ($work !== null && $work['status']->isOpen()) {
                return null;
            }
            $status = $work['status'] ?? WorkStatus::FAILED;
            $said = $this->lastWords($helper);
            $made = $this->documents($helper);
            $reports[] = [
                'title' => $helper->getTitle(),
                'status' => $status->value,
                'report' => mb_strlen($said) > self::REPORT ? mb_substr($said, 0, self::REPORT) . "\n[Rapport coupé ici : il dépasse " . self::REPORT . ' caractères.]' : $said,
            ] + ($status === WorkStatus::FAILED ? ['problem' => $this->events->problem($helper) ?? 'Cette aide s\'est arrêtée avant la fin.'] : [])
              + ($made === [] ? [] : ['documents' => $made]);
        }
        $files = array_values(array_filter(
            $this->attachments->of($call->getConversation()),
            static fn(ConversationAttachmentEntity $f): bool => $f->getMessage() === $call->getMessage() && $f->getProducedAs() !== null && !$f->isInternal(),
        ));

        return ['reports' => $reports] + ($files === [] ? [] : ['files' => array_map(static fn(ConversationAttachmentEntity $f): array => ['id' => (string) $f->getId(), 'name' => $f->getName()], $files)]);
    }

    /** @return list<array{id:string,title:string,status:string}> The helpers of a call, as the page shows them while they work. */
    public function view(ConversationToolCallEntity $call): array
    {
        return array_map(fn(ConversationEntity $h): array => [
            'id' => (string) $h->getId(),
            'title' => $h->getTitle(),
            'status' => ($this->works->last($h)['status'] ?? WorkStatus::QUEUED)->value,
        ], $this->of($call));
    }

    /** The report of a helper, or what it had written when it was cut short. */
    public function lastWords(ConversationEntity $helper): string
    {
        $answers = $this->em->getRepository(ConversationMessageEntity::class)->findBy(['conversation' => $helper, 'role' => MessageRole::ASSISTANT], ['position' => 'DESC']);
        foreach ($answers as $answer) {
            $said = trim(implode("\n\n", array_column(array_filter($answer->getContent(), static fn(array $b): bool => ($b['type'] ?? '') === 'text'), 'text')));
            if ($said !== '') {
                return $said;
            }
        }

        return '';
    }

    /** @return list<array{id:string,title:string}> The documents a helper wrote or corrected: what its tools say, not what it says. */
    private function documents(ConversationEntity $helper): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn(
            "SELECT result FROM conversation_tool_call WHERE conversation_id = ? AND name IN ('write_document', 'edit_document') AND status = 'done' ORDER BY id",
            [$helper->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $made = [];
        foreach ($rows as $row) {
            $result = json_decode((string) $row, true);
            if (is_string($result['id'] ?? null)) {
                $made[$result['id']] = ['id' => $result['id'], 'title' => (string) ($result['title'] ?? '')];
            }
        }

        return array_values($made);
    }
}
