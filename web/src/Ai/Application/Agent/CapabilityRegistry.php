<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ToolRefusal;
use Throwable;

/**
 * Unified, server-governed registry of every DemoBox agent capability.
 * Holds native `AgentToolInterface` tools AND adapted `ConversationTool` tools,
 * filtering definitions and calls strictly through `CapabilityProfile` and
 * Criterion 14 confirmation guards.
 */
class CapabilityRegistry
{
    /** @var array<string, AgentToolInterface> */
    private array $tools = [];

    /** @param iterable<AgentToolInterface|ConversationTool> $tools */
    public function __construct(iterable $tools = [])
    {
        foreach ($tools as $tool) {
            if ($tool instanceof AgentToolInterface) {
                $this->register($tool);
            } elseif ($tool instanceof ConversationTool) {
                $this->registerConversationTool($tool);
            }
        }
    }

    public function register(AgentToolInterface $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    public function registerConversationTool(ConversationTool $tool): void
    {
        // Native AgentToolInterface takes precedence if already registered under the same name.
        if (isset($this->tools[$tool->name()]) && !$this->tools[$tool->name()] instanceof ConversationToolAdapter) {
            return;
        }
        $this->tools[$tool->name()] = new ConversationToolAdapter($tool);
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /** @return list<string> */
    public function names(?CapabilityProfile $profile = null): array
    {
        $names = array_keys($this->tools);
        if ($profile === null) {
            return $names;
        }

        return array_values(array_filter($names, static fn(string $n): bool => $profile->allows($n)));
    }

    /** @return list<array<string,mixed>> */
    public function definitionsFor(CapabilityProfile $profile): array
    {
        $out = [];
        foreach ($this->tools as $name => $tool) {
            if ($profile->allows($name)) {
                $out[] = $tool->definition();
            }
        }

        return $out;
    }

    /**
     * Criterion 14 server-side confirmation check combining global `ConversationToolbox::CONFIRMED`,
     * profile-specific `extraConfirmedTools`, and tool-level `AgentConfirmedWhenInterface`.
     *
     * @param array<string,mixed> $input
     */
    public function needsConfirmation(string $name, AgentContext $context, CapabilityProfile $profile, array $input = []): bool
    {
        if (in_array($name, ConversationToolbox::CONFIRMED, true)) {
            return true;
        }
        if (in_array($name, $profile->extraConfirmedTools, true)) {
            return true;
        }
        $tool = $this->tools[$name] ?? null;
        if (!$tool instanceof AgentConfirmedWhenInterface) {
            return false;
        }
        try {
            return $tool->needsConfirmation($context, $input);
        } catch (Throwable) {
            // In doubt, require explicit human click.
            return true;
        }
    }

    /**
     * Executes a tool strictly within the granted `CapabilityProfile`.
     *
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool} [result, failed]
     */
    public function call(string $name, AgentContext $context, CapabilityProfile $profile, array $input): array
    {
        if (!$profile->allows($name)) {
            return [['error' => "L'outil {$name} n'est pas autorisé sur cette surface."], true];
        }
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return [['error' => "L'outil {$name} n'existe pas."], true];
        }
        try {
            return [$tool->execute($context, $input), false];
        } catch (Throwable $e) {
            return [['error' => $e->getMessage()] + ($e instanceof ToolRefusal ? ['shown' => $e->shown] : []), true];
        }
    }
}
