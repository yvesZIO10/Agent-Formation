<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A tool the plan closes is closed on the server too (r01): its page only showed
 * a lock, and a direct call went through. The same rule as the page: the
 * platform option, then the workspace plan's switch. The models a plan grants
 * are checked apart, by each tool's own command.
 */
final class StudioFeatureGate
{
    /** The platform option key => the plan config property. */
    private const PLAN = [
        'imagine' => 'imagine', 'video' => 'video', 'composer' => 'composer', 'voiceover' => 'voiceover',
        'voice_isolator' => 'voiceIsolator', 'transcriber' => 'transcriber', 'classifier' => 'classifier',
    ];

    public function __construct(#[Inject('option.features')] private mixed $options = null)
    {
    }

    public function allows(WorkspaceEntity $workspace, string $feature): bool
    {
        $plan = self::PLAN[$feature] ?? null;
        if ($plan === null || !($this->options[$feature]['is_enabled'] ?? false)) { return false; }

        return (bool) ($workspace->getSubscription()?->getPlan()->getConfig()->{$plan}->isEnabled ?? false);
    }

    public function assert(WorkspaceEntity $workspace, string $feature): void
    {
        if ($this->allows($workspace, $feature)) { return; }

        throw new HttpException(
            __('This tool isn’t included in your workspace’s plan.'),
            StatusCode::FORBIDDEN,
            errorCode: 'feature_not_in_plan',
        );
    }
}
