<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

use Closure;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Surface-agnostic execution context passed to every unified agent tool and runtime turn.
 * Decouples platform capabilities from `ConversationEntity` so SOP Studio, Learner Assistant,
 * Live Agents, Post-Production, and Creator Chat all share the exact same tool ecosystem.
 */
final readonly class AgentContext
{
    public const SURFACE_CHAT = 'chat';
    public const SURFACE_SOP = 'sop';
    public const SURFACE_LEARNER = 'learner';
    public const SURFACE_POSTPROD = 'postprod';
    public const SURFACE_WEBINAR_PREP = 'webinar_prep';
    public const SURFACE_WEBINAR_LIVE = 'webinar_live';

    /**
     * @param ?Closure(string, array<string,mixed>): void $onEvent
     * @param array<string,mixed> $metadata
     */
    public function __construct(
        public WorkspaceEntity $workspace,
        public ?UserEntity $user,
        public ?WorkspaceMembershipRole $role,
        public string $surface,
        public ?string $subjectId = null,
        public ?ConversationEntity $conversation = null,
        public ?Closure $onEvent = null,
        public array $metadata = [],
    ) {
    }

    public function isCreator(): bool
    {
        return $this->role !== null && $this->role !== WorkspaceMembershipRole::LEARNER;
    }

    /** @param array<string,mixed> $payload */
    public function emit(string $event, array $payload): void
    {
        if ($this->onEvent !== null) {
            ($this->onEvent)($event, $payload);
        }
    }
}
