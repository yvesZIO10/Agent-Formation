<?php

declare(strict_types=1);

namespace Conversation\Application;

use Shared\Domain\ProviderNames;
use Conversation\Domain\Entities\ConversationEntity;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * The tools of the thread. The list of those that wait for a click lives
 * here, in the code of the server: neither Claude, nor a tool, nor a text
 * read on a screen can shorten it (criterion 14).
 */
class ConversationToolbox
{
    /** Validate, record, clarify interactively, and later publish, assign, send to employees. */
    public const CONFIRMED = [
        'ask_questions',
        'validate_scenario',
        // A montage replaces the video its learners see (23/11): after the preview, on a click.
        'mount_video',
        // A 2D HyperFrames lesson renders on the server after preview keyframes, on a click (PR 3).
        'render_2d_video',
        'start_recording',
        'build_course',
        'publish_course',
        'assign_course',
        'post_announcement',
        'send_to_learners',
    ];

    /** @var array<string,ConversationTool> */
    private array $tools = [];

    /** @param iterable<ConversationTool> $tools */
    public function __construct(iterable $tools = [])
    {
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    public function register(ConversationTool $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    /**
     * A tool of the list always waits; one that says when (a quiz of a published course) waits then,
     * judged by the server on what is stored, never on what Claude claims.
     *
     * @param array<string,mixed> $input
     */
    public function needsConfirmation(string $name, ?ConversationEntity $conversation = null, array $input = []): bool
    {
        if (in_array($name, self::CONFIRMED, true)) {
            return true;
        }
        $tool = $this->tools[$name] ?? null;
        if (!$tool instanceof ConfirmedWhen || $conversation === null) {
            return false;
        }
        try {
            return $tool->needsConfirmation($conversation, $input);
        } catch (Throwable) {
            // In doubt, a click.
            return true;
        }
    }

    public function publicationIssue(string $name, ConversationEntity $conversation, array $input): ?string
    {
        $tool = $this->tools[$name] ?? null;
        return $tool instanceof Tools\BuildPathTool ? $tool->publicationIssue($conversation, $input) : null;
    }

    /** @return list<array<string,mixed>> */
    public function definitions(): array
    {
        return array_values(array_map(static fn(ConversationTool $tool): array => $tool->definition(), $this->tools));
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool} The result, and whether it failed.
     */
    public function call(string $name, ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return [['error' => "L'outil {$name} n'existe pas."], true];
        }
        try {
            return [$tool->call($conversation, $user, $input), false];
        } catch (Throwable $e) {
            // What Claude reads: the message, never a trace or a path.
            // A supplier of the platform is never named to the creator, even through the agent (07/12).
            return [['error' => ProviderNames::hide($e->getMessage())] + ($e instanceof ToolRefusal ? ['shown' => ProviderNames::hide($e->shown)] : []), true];
        }
    }
}
