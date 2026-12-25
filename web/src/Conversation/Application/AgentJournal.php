<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Application\Tools\ChromeBrowserTool;
use Conversation\Application\Tools\CloudBrowserTool;
use Conversation\Application\Tools\OpenConversationTool;
use Conversation\Application\Tools\ScheduleTool;
use Conversation\Application\Tools\UseConnectedToolTool;
use Conversation\Domain\Entities\AgentActionEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the agent did in a company, for who manages it, and for each creator what it did for them.
 *
 * A thread belongs to its creator alone: a line names the action and what it touched in the company, never what was said
 * or written there.
 */
class AgentJournal
{
    /** What they make stays in the thread: its name is its creator's to give. */
    private const PRIVATE = ['write_document', 'edit_document', 'edit_presentation', ScheduleTool::NAME, OpenConversationTool::NAME];

    /** They act on the agent itself, or ask something of the creator. */
    private const WITHIN = ['ask_questions', 'propose_plan', ...SubAgents::CALLS];

    /** A page is moved about in a hundred small gestures: the one that commits its creator is the one they clicked. */
    private const BROWSERS = [CloudBrowserTool::NAME, ChromeBrowserTool::NAME];

    public function __construct(private EntityManagerInterface $em, private ConversationToolbox $toolbox)
    {
    }

    /** Written with the call, by the caller's flush. What only looks leaves no line. */
    public function write(ConversationToolCallEntity $call, UserEntity $user): void
    {
        $name = $call->getName();
        if (
            in_array($name, self::WITHIN, true)
            || (in_array($name, self::BROWSERS, true) && $call->getDecidedAt() === null)
            || $this->toolbox->isReadOnly($name, $call->getInput())
        ) {
            return;
        }
        $subject = trim((string) preg_replace('/\s+/u', ' ', (string) $this->subject($call)));
        $this->em->persist(new AgentActionEntity($call, $user, $subject === '' ? null : mb_strimwidth($subject, 0, 250, '…')));
    }

    /**
     * The latest first.
     *
     * @param ?UserEntity $of Only what was done for this person.
     * @param ?Id $before Only what is older than this line.
     * @return list<AgentActionEntity>
     */
    public function read(WorkspaceEntity $workspace, ?UserEntity $of, ?Id $before, int $limit): array
    {
        // An id grows with time.
        $lines = $this->em->createQueryBuilder()->select('a', 'u', 'c')->from(AgentActionEntity::class, 'a')
            ->leftJoin('a.user', 'u')->leftJoin('a.conversation', 'c')
            ->where('a.workspace = :workspace')->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->orderBy('a.id.value', 'DESC')->setMaxResults($limit);
        if ($of !== null) {
            $lines->andWhere('a.user = :user')->setParameter('user', $of->getId()->getValue()->getBytes(), ParameterType::BINARY);
        }
        if ($before !== null) {
            $lines->andWhere('a.id.value < :before')->setParameter('before', $before->getValue()->getBytes(), ParameterType::BINARY);
        }

        return $lines->getQuery()->getResult();
    }

    private function subject(ConversationToolCallEntity $call): ?string
    {
        [$input, $result, $home] = [$call->getInput(), $call->getResult() ?? [], $call->getConversation()->home()];
        if (in_array($call->getName(), self::PRIVATE, true)) {
            return null;
        }
        switch ($call->getName()) {
            case 'call_app_api':
                // In the words of the application: the sentence of the agent is its own.
                $action = AppApiPolicy::describeFromInput($home, $input);
                $named = array_filter(array_intersect_key((array) ($input['body'] ?? []), array_flip(['name', 'title', 'email', 'role', 'status'])), 'is_string');
                $course = preg_match('#/courses/([0-9a-f-]{36})#i', $action['path'], $of) === 1 && Uuid::isValid($of[1])
                    ? $this->em->find(CourseEntity::class, new Id($of[1]))?->getTitle() : null;

                return implode(' · ', array_filter([$action['label'], $course, ...array_values($named)]));
            case 'use_connected_tool':
                return implode(' · ', UseConnectedToolTool::named($input));
            case 'memory':
                $path = $input['new_path'] ?? $input['path'] ?? null;

                return is_string($path) ? (($input['command'] ?? '') === 'delete' ? "effacée · {$path}" : $path) : null;
            case ChromeBrowserTool::NAME:
            case CloudBrowserTool::NAME:
                $buttons = array_unique(array_filter(array_column((array) ($input['sends'] ?? []), 'by')));

                return ($buttons === [] ? '' : '« ' . implode(' », « ', $buttons) . ' » · ') . CloudBrowserTool::sites($call);
        }
        // What came of it knows its name better than what was asked for.
        foreach ([$result['course'] ?? null, $result['path'] ?? null, $result['webinar'] ?? null, $result, $input] as $of) {
            if (is_array($of) && is_string($of['title'] ?? null) && trim($of['title']) !== '') {
                return $of['title'];
            }
        }
        $course = $input['course'] ?? $input['course_id'] ?? null;
        if (is_string($course)) {
            return Uuid::isValid($course) ? $this->em->find(CourseEntity::class, new Id($course))?->getTitle() : null;
        }

        return $home->getTrainingRequest()?->getTitle();
    }
}
