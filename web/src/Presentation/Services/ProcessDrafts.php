<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\AgentAudience;
use WorkFolder\Application\WorkSystems\WorkSystemBlueprintGenerator;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A process drawn by the AI from a sentence (trou n°13, lot 4). The drawing comes back unsaved:
 * the editor opens it for a person to read and save. Positions and Agents are named by the AI
 * and matched here to the workspace's own; a name it invents becomes « whoever launches ».
 */
class ProcessDrafts
{
    private const TYPES = ['task', 'agent', 'approval', 'client', 'notify', 'wait', 'end'];
    private const WAIT_EVENTS = ['task.completed', 'meeting.transcribed', 'folder.document_added', 'folder.created'];

    public function __construct(
        private WorkSystemBlueprintGenerator $generator,
        private AgentAudience $audience,
    ) {
    }

    /** @param list<array{id: string, name: string}> $agents the Agents that may work alone */
    public function draw(WorkspaceEntity $workspace, string $description, array $agents, string $locale): array
    {
        $positions = $this->audience->settings($workspace)['positions'] ?? [];
        $answer = $this->generator->json($workspace, self::prompt($description, $positions, $agents, $locale));

        return $this->shape($answer, $positions, $agents);
    }

    /** The AI's answer as a drawing: known blocks only, joined arrows, people matched, laid out left to right. */
    public function shape(array $answer, array $positions, array $agents): array
    {
        $nodes = [['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []]];
        foreach (array_slice((array) ($answer['steps'] ?? []), 0, 40) as $index => $step) {
            $step = (array) $step;
            $type = (string) ($step['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                continue;
            }
            $nodes[] = [
                'id' => 's' . $index, 'type' => $type,
                'label' => mb_substr(trim((string) ($step['label'] ?? '')), 0, 120),
                'config' => self::config($type, $step, $positions, $agents), 'key' => (string) ($step['id'] ?? $index),
            ];
        }
        if (!in_array('end', array_column($nodes, 'type'), true)) {
            $nodes[] = ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => [], 'key' => 'end'];
        }

        $edges = self::edges($nodes, (array) ($answer['steps'] ?? []));

        return [
            'name' => mb_substr(trim((string) ($answer['name'] ?? '')), 0, 120),
            'description' => mb_substr(trim((string) ($answer['description'] ?? '')), 0, 500),
            'nodes' => self::laidOut($nodes, $edges),
            'edges' => $edges,
        ];
    }

    private static function config(string $type, array $step, array $positions, array $agents): array
    {
        $who = self::who((string) ($step['position'] ?? ''), $positions);

        return match ($type) {
            'task', 'approval' => ['who' => $who, 'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0)))],
            'notify' => ['who' => $who, 'message' => mb_substr(trim((string) ($step['message'] ?? '')), 0, 1000)],
            'agent' => [
                'agent_id' => self::named((string) ($step['agent'] ?? ''), $agents) ?? ($agents[0]['id'] ?? ''),
                'prompt' => mb_substr(trim((string) ($step['instruction'] ?? '')), 0, 4000),
                'credit_cap' => null,
            ],
            // Or an event of the folder, as the editor offers (27/10).
            'wait' => in_array($step['event'] ?? '', self::WAIT_EVENTS, true)
                ? ['event' => $step['event']]
                : ['days' => max(0, min(365, (int) ($step['days'] ?? 1))), 'hours' => 0],
            default => [],
        };
    }

    private static function who(string $position, array $positions): array
    {
        $positionId = self::named($position, $positions);

        return $positionId === null
            ? ['type' => 'launcher', 'id' => null]
            : ['type' => 'position', 'id' => $positionId];
    }

    private static function named(string $name, array $list): ?string
    {
        $wanted = mb_strtolower(trim($name));
        foreach ($list as $item) {
            if ($wanted !== '' && mb_strtolower(trim((string) $item['name'])) === $wanted) {
                return (string) $item['id'];
            }
        }

        return null;
    }

    /**
     * Each step leads to the next one unless it names where it goes; a yes / no step names
     * both (« yes » and « no »), the « no » usually going back to an earlier step.
     */
    private static function edges(array $nodes, array $steps): array
    {
        $byKey = array_column($nodes, 'id', 'key');
        $edges = [['from' => 'start', 'to' => $nodes[1]['id'] ?? 'end', 'port' => 'next']];
        $count = count($nodes);
        for ($index = 1; $index < $count; ++$index) {
            $node = $nodes[$index];
            if ($node['type'] === 'end') {
                continue;
            }
            $following = $nodes[$index + 1]['id'] ?? null;
            $step = (array) ($steps[(int) substr($node['id'], 1)] ?? []);
            $ports = in_array($node['type'], ProcessTemplates::GATES, true) ? ['yes', 'no'] : ['next'];
            foreach ($ports as $port) {
                $named = (string) ($step[$port === 'next' ? 'then' : $port] ?? '');
                $target = $byKey[$named] ?? ($port === 'no' ? null : $following);
                if ($target !== null && $target !== $node['id']) {
                    $edges[] = ['from' => $node['id'], 'to' => $target, 'port' => $port];
                }
            }
        }

        return $edges;
    }

    /** Left to right by distance from the start; a branch sits under the main line. */
    private static function laidOut(array $nodes, array $edges): array
    {
        $depth = ['start' => 0];
        $queue = ['start'];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($edges as $edge) {
                if ($edge['from'] === $current && !isset($depth[$edge['to']])) {
                    $depth[$edge['to']] = $depth[$current] + 1;
                    $queue[] = $edge['to'];
                }
            }
        }
        $rows = [];
        foreach ($nodes as &$node) {
            $column = $depth[$node['id']] ?? count($depth);
            $rows[$column] = ($rows[$column] ?? -1) + 1;
            $node += ['x' => $column * 300, 'y' => $rows[$column] * 150];
            unset($node['key']);
        }

        return $nodes;
    }

    private static function prompt(string $description, array $positions, array $agents, string $locale): string
    {
        $names = static fn (array $list): string => $list === []
            ? '(none)'
            : implode(', ', array_map(static fn (array $item): string => (string) $item['name'], $list));
        $positionNames = $names($positions);
        $agentNames = $names($agents);

        return <<<PROMPT
            You draw a work process for an agency, as JSON only, no prose.
            Write every label, message and instruction in this language: {$locale}.

            The process to draw: {$description}

            Return {"name": "...", "description": "one sentence", "steps": [...]}, the steps in order.
            Each step: {"id": "short-id", "type": "...", "label": "a few words", ...}.
            Types:
            - "task": a person does something. Add "position" (one of the positions below, or "") and "due_days".
            - "agent": an AI Agent works on the folder. Add "agent" (one of the Agents below) and "instruction".
            - "approval": a person approves or refuses. Add "position", "yes" and "no" (ids of the steps to go to).
            - "client": wait for the client's answer to a presentation. Add "yes" and "no".
            - "notify": tell a person. Add "position" and "message".
            - "wait": wait some days (add "days"), or an event of the folder (add "event": "task.completed",
              "meeting.transcribed", "folder.document_added" or "folder.created").
            - "end": the process ends.
            A step goes on to the next one, unless it says "then": "id". A refusal ("no") usually goes back
            to the step that must be redone. Keep it short: 4 to 12 steps.

            Positions of the workspace: {$positionNames}
            Agents that may work alone: {$agentNames}
            PROMPT;
    }
}
