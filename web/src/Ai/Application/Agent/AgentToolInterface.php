<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

/**
 * Unified tool contract usable across every DemoBox AI surface (Chat, SOP Studio,
 * Learner Assistant, Post-Production, Live Agents).
 */
interface AgentToolInterface
{
    public function name(): string;

    /** @return array<string,mixed> Messages API tool definition (name, description, input_schema). */
    public function definition(): array;

    /**
     * @param array<string,mixed> $input Untrusted model arguments.
     * @return array<string,mixed> Structured tool output read back by the model.
     */
    public function execute(AgentContext $context, array $input): array;
}
