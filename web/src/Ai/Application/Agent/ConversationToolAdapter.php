<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;

/**
 * Bridges existing `ConversationTool` implementations into the surface-agnostic
 * `AgentToolInterface` registry without breaking any existing chat tool signatures.
 */
final class ConversationToolAdapter implements AgentToolInterface, AgentConfirmedWhenInterface
{
    public function __construct(private ConversationTool $inner)
    {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function definition(): array
    {
        return $this->inner->definition();
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->conversation === null || $context->user === null) {
            throw new ToolRefusal(
                "L'outil {$this->inner->name()} nécessite un fil de conversation créateur actif.",
                "Ouvre ou sélectionne une conversation créateur avant d'appeler cet outil.",
            );
        }

        return $this->inner->call($context->conversation, $context->user, $input);
    }

    public function needsConfirmation(AgentContext $context, array $input): bool
    {
        if (!$this->inner instanceof ConfirmedWhen || $context->conversation === null) {
            return false;
        }

        return $this->inner->needsConfirmation($context->conversation, $input);
    }

    public function unwrap(): ConversationTool
    {
        return $this->inner;
    }
}
