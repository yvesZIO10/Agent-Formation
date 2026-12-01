<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

/**
 * Optional server-side confirmation predicate for `AgentToolInterface` tools
 * whose click-confirmation depends on live state (Criterion 14).
 */
interface AgentConfirmedWhenInterface
{
    /** @param array<string,mixed> $input */
    public function needsConfirmation(AgentContext $context, array $input): bool;
}
