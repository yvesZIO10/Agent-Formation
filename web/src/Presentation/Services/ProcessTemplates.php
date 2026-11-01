<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\RoutineEvents;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Validation\ValidationException;
use Throwable;

/**
 * A process (trou n°13): blocks drawn on a canvas and joined by arrows, kept as a `process` record.
 * Blocks: start, task (a person's task), agent, approval (yes / no), client (the client's answer, yes / no),
 * notify, wait, end. Checked here before it is saved, so a launched run never meets a broken drawing.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class ProcessTemplates
{
    public const KIND = 'process';
    public const TYPES = ['start', 'task', 'agent', 'approval', 'client', 'notify', 'wait', 'end'];
    private const WAIT_EVENTS = [
        RoutineEvents::FOLDER_DOCUMENT, RoutineEvents::MEETING, RoutineEvents::TASK_COMPLETED,
        RoutineEvents::FOLDER_CREATED,
    ];
    /** The blocks that answer yes or no: the only way a process may loop back. */
    public const GATES = ['approval', 'client'];
    private const MAX_NODES = 60;
    private const WHO = ['position', 'user', 'launcher'];

    public function __construct(private MissionStore $store)
    {
    }

    /** @return list<array<string, mixed>> the workspace's processes, newest first */
    public function all(string $workspaceId): array
    {
        $rows = [];
        foreach ($this->store->all(self::KIND, $workspaceId) as $row) {
            if ($row['status'] !== 'deleted') {
                $rows[] = self::view($row);
            }
        }
        usort($rows, static fn (array $left, array $right): int => $right['updated_at'] <=> $left['updated_at']);

        return $rows;
    }

    public function get(string $processId, string $workspaceId): array
    {
        try {
            $row = $this->store->get($processId, $workspaceId);
        } catch (Throwable $error) {
            throw new ValidationException(__('Unknown process.'), 'id', previous: $error);
        }
        if ($row['kind'] !== self::KIND || $row['status'] === 'deleted') {
            throw new ValidationException(__('Unknown process.'), 'id');
        }

        return $row;
    }

    public function save(string $workspaceId, string $userId, array $input): array
    {
        $payload = self::checked($input);
        if (!empty($input['id'])) {
            $row = $this->get((string) $input['id'], $workspaceId);
            $row['payload'] = $payload + ['updated_by' => $userId];

            return self::view($this->store->save($row));
        }
        $key = 'process:' . bin2hex(random_bytes(8));

        return self::view($this->store->create(self::KIND, $workspaceId, $userId, $key, $payload, null, 'active'));
    }

    public function delete(string $processId, string $workspaceId): void
    {
        $row = $this->get($processId, $workspaceId);
        $row['status'] = 'deleted';
        $this->store->save($row);
    }

    public static function view(array $row): array
    {
        return ['id' => $row['id'], 'updated_at' => (int) $row['updated_at']] + $row['payload'];
    }

    /** The drawing as it will be kept, or a ValidationException that says what to fix. */
    public static function checked(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ValidationException(__('Give the process a name.'), 'name');
        }
        $nodes = self::nodes(is_array($input['nodes'] ?? null) ? $input['nodes'] : []);
        $edges = self::edges(is_array($input['edges'] ?? null) ? $input['edges'] : [], $nodes);
        self::assertShape($nodes, $edges);

        return [
            'name' => $name,
            'description' => mb_substr(trim((string) ($input['description'] ?? '')), 0, 500),
            'nodes' => array_values($nodes),
            'edges' => $edges,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function nodes(array $input): array
    {
        if (count($input) > self::MAX_NODES) {
            throw new ValidationException(__('A process holds at most 60 blocks.'), 'nodes');
        }
        $nodes = [];
        foreach ($input as $node) {
            $node = (array) $node;
            $nodeId = (string) ($node['id'] ?? '');
            $type = (string) ($node['type'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $nodeId) || !in_array($type, self::TYPES, true)) {
                throw new ValidationException(__('A block is not valid.'), 'nodes');
            }
            $label = mb_substr(trim((string) ($node['label'] ?? '')), 0, 120);
            $config = self::config($type, is_array($node['config'] ?? null) ? $node['config'] : [], $label);
            $nodes[$nodeId] = [
                'id' => $nodeId, 'type' => $type, 'label' => $label, 'config' => $config,
                'x' => (float) ($node['x'] ?? 0), 'y' => (float) ($node['y'] ?? 0),
            ];
        }

        return $nodes;
    }

    private static function config(string $type, array $config, string $label): array
    {
        return match ($type) {
            'task', 'approval' => ['who' => self::who($config['who'] ?? null, $label)]
                + ['due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0)))],
            'agent' => self::agentConfig($config, $label),
            'notify' => [
                'who' => self::who($config['who'] ?? null, $label),
                'message' => mb_substr(trim((string) ($config['message'] ?? '')), 0, 1000),
            ],
            'wait' => self::waitConfig($config, $label),
            default => [],
        };
    }

    private static function who(mixed $who, string $label): array
    {
        $who = is_array($who) ? $who : [];
        $type = (string) ($who['type'] ?? '');
        if (!in_array($type, self::WHO, true) || ($type !== 'launcher' && trim((string) ($who['id'] ?? '')) === '')) {
            throw new ValidationException(__('Choose who handles “:label”.', [':label' => $label]), 'nodes');
        }

        return ['type' => $type, 'id' => $type === 'launcher' ? null : (string) $who['id']];
    }

    private static function agentConfig(array $config, string $label): array
    {
        $agentId = trim((string) ($config['agent_id'] ?? ''));
        $prompt = trim((string) ($config['prompt'] ?? ''));
        if ($agentId === '' || $prompt === '') {
            $message = __('Choose the Agent and its instruction for “:label”.', [':label' => $label]);
            throw new ValidationException($message, 'nodes');
        }
        $cap = (float) ($config['credit_cap'] ?? 0);

        return [
            'agent_id' => $agentId, 'prompt' => mb_substr($prompt, 0, 4000), 'credit_cap' => $cap > 0 ? $cap : null,
        ];
    }

    private static function waitConfig(array $config, string $label): array
    {
        // Or an event of the folder (trou n°13, 26/10): the client's answer has its own block.
        $event = (string) ($config['event'] ?? '');
        if ($event !== '') {
            if (!in_array($event, self::WAIT_EVENTS, true)) {
                throw new ValidationException(__('Choose what “:label” waits for.', [':label' => $label]), 'nodes');
            }

            return ['event' => $event];
        }
        $days = max(0, min(365, (int) ($config['days'] ?? 0)));
        $hours = max(0, min(23, (int) ($config['hours'] ?? 0)));
        if ($days === 0 && $hours === 0) {
            throw new ValidationException(__('Say how long “:label” waits.', [':label' => $label]), 'nodes');
        }

        return ['days' => $days, 'hours' => $hours];
    }

    /** @return list<array{from: string, to: string, port: string}> */
    private static function edges(array $input, array $nodes): array
    {
        $edges = [];
        foreach ($input as $edge) {
            $edge = (array) $edge;
            $from = (string) ($edge['from'] ?? '');
            $target = (string) ($edge['to'] ?? '');
            if (!isset($nodes[$from], $nodes[$target]) || $from === $target) {
                throw new ValidationException(__('An arrow joins nothing.'), 'edges');
            }
            $gate = in_array($nodes[$from]['type'], self::GATES, true);
            $port = $gate ? (string) ($edge['port'] ?? '') : 'next';
            if ($gate && !in_array($port, ['yes', 'no'], true)) {
                throw new ValidationException(__('An arrow leaving a yes / no block must say yes or no.'), 'edges');
            }
            $edges[$from . '|' . $target . '|' . $port] = ['from' => $from, 'to' => $target, 'port' => $port];
        }

        return array_values($edges);
    }

    private static function assertShape(array $nodes, array $edges): void
    {
        $starts = array_keys(array_filter($nodes, static fn (array $node): bool => $node['type'] === 'start'));
        if (count($starts) !== 1) {
            throw new ValidationException(__('A process has exactly one start.'), 'nodes');
        }
        foreach ($edges as $edge) {
            if ($nodes[$edge['to']]['type'] === 'start' || $nodes[$edge['from']]['type'] === 'end') {
                throw new ValidationException(__('Nothing comes back to the start, nothing leaves an end.'), 'edges');
            }
        }
        $reached = self::reachable($starts[0], $edges);
        foreach ($nodes as $nodeId => $node) {
            if (!isset($reached[$nodeId])) {
                $message = __('“:label” is not joined to the start.', [':label' => $node['label']]);
                throw new ValidationException($message, 'edges');
            }
        }
        if (!in_array('end', array_column($nodes, 'type'), true)) {
            throw new ValidationException(__('A process needs an end.'), 'nodes');
        }
        self::assertLoopsThroughGates($nodes, $edges);
    }

    /** @return array<string, true> */
    private static function reachable(string $start, array $edges): array
    {
        $reached = [$start => true];
        $queue = [$start];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($edges as $edge) {
                if ($edge['from'] === $current && !isset($reached[$edge['to']])) {
                    $reached[$edge['to']] = true;
                    $queue[] = $edge['to'];
                }
            }
        }

        return $reached;
    }

    /** A loop that no yes / no block can leave would run for ever: refuse it. */
    private static function assertLoopsThroughGates(array $nodes, array $edges): void
    {
        $plain = array_filter(
            $edges,
            static fn (array $edge): bool => !in_array($nodes[$edge['from']]['type'], self::GATES, true),
        );
        $incoming = array_fill_keys(array_keys($nodes), 0);
        foreach ($plain as $edge) {
            ++$incoming[$edge['to']];
        }
        $queue = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));
        $seen = 0;
        while ($queue !== []) {
            $current = array_shift($queue);
            ++$seen;
            foreach ($plain as $edge) {
                if ($edge['from'] === $current && --$incoming[$edge['to']] === 0) {
                    $queue[] = $edge['to'];
                }
            }
        }
        if ($seen !== count($nodes)) {
            throw new ValidationException(__('A loop must go back through a yes / no block.'), 'edges');
        }
    }
}
