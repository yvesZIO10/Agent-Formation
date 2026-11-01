<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Validation\ValidationException;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * A process launched on a folder (trou n°13), kept as a `process_run` record under that folder.
 * It holds a copy of the drawing, so editing the process later never changes a run under way.
 * The cron moves every active run each minute; a decision or a launch moves it at once.
 * Branches run side by side; a block reached again (a « no » looping back) starts again.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ProcessRuns
{
    public const KIND = 'process_run';
    /** A block started this many times in one run is a loop no one is answering: the run stops. */
    private const MAX_REPEATS = 20;

    public function __construct(
        private MissionStore $store,
        private ProcessTemplates $templates,
        private ProcessSteps $steps,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $folderService,
        private UserRepositoryInterface $users,
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
    ) {
    }

    public function launch(string $processId, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $process = $this->templates->get($processId, $workspaceId)['payload'];
        try {
            $this->steps->assertAgents($process['nodes'], $folder, $launcher);
        } catch (Throwable $error) {
            $message = __('An Agent of this process cannot work on its own yet.');
            throw new ValidationException($message, 'id', previous: $error);
        }
        $taskFolder = $this->taskFolder($folder, $process['name'], $launcher);
        $nodes = array_column($process['nodes'], null, 'id');
        $start = array_key_first(array_filter($nodes, static fn (array $node): bool => $node['type'] === 'start'));
        $payload = [
            'process_id' => $processId, 'name' => $process['name'], 'folder_id' => (string) $folder->getId(),
            'task_folder_id' => (string) $taskFolder->getId(), 'launcher_id' => (string) $launcher->getId(),
            'nodes' => $nodes, 'edges' => $process['edges'], 'steps' => [], 'history' => [], 'started_at' => time(),
        ];
        $key = 'process-run:' . bin2hex(random_bytes(8));
        $owner = (string) $launcher->getId();
        $folderId = (string) $folder->getId();
        $run = $this->store->create(self::KIND, $workspaceId, $owner, $key, $payload, $folderId, 'active');

        return $this->advance($this->activate($run, (string) $start, $folder, $taskFolder, $launcher));
    }

    /** Moves the run as far as it can go now, then saves it. */
    public function advance(array $run): array
    {
        if ($run['status'] !== 'active') {
            return $run;
        }
        [$folder, $taskFolder, $launcher] = $this->context($run);
        for ($round = 0; $round < 50; ++$round) {
            $ended = $this->endedSteps($run, $folder, $taskFolder);
            if ($ended === []) {
                break;
            }
            foreach ($ended as $nodeId => $port) {
                $run = $this->leave($run, $nodeId, $port, $folder, $taskFolder, $launcher);
            }
        }
        $run['status'] = self::status($run);
        $run['next_at'] = time() + 60;

        return $this->store->save($run);
    }

    /** Yes or no on an approval step: by the person it was given to, or whoever launched the run. */
    public function decide(array $run, string $nodeId, UserEntity $user, bool $approve, string $reason): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? null;
        $node = $run['payload']['nodes'][$nodeId] ?? null;
        $waiting = $run['status'] === 'active'
            && ($node['type'] ?? '') === 'approval'
            && ($step['status'] ?? '') === 'active';
        if (!$waiting) {
            throw new ValidationException(__('This step no longer waits for an answer.'), 'node');
        }
        $task = $this->tasks->ofId(new Id((string) $step['task_id']));
        $userId = (string) $user->getId();
        if ((string) $task->getAssignee()?->getId() !== $userId && $run['payload']['launcher_id'] !== $userId) {
            throw new ValidationException(__('Only the person this step was given to answers it.'), 'node');
        }
        $metadata = (array) $task->getMetadata();
        $task->setMetadata($metadata + ['process_reason' => mb_substr(trim($reason), 0, 1000), 'process_by' => $userId])
            ->setStatus($approve ? WorkFolderTaskStatus::DONE : WorkFolderTaskStatus::CANCELLED);
        $this->tasks->flush();
        // An approval given is a task done, for the routines too (27/10).
        if ($approve) {
            $this->missionEvents?->taskCompleted($task);
        }

        return $this->advance($run);
    }

    /** A task given by a run changed: the run moves on at once. Its trouble is never the task's. */
    public function taskChanged(WorkFolderTaskEntity $task): void
    {
        $runId = $task->getMetadata()['process_run'] ?? null;
        if (!is_string($runId)) {
            return;
        }
        try {
            $this->advance($this->get($runId, (string) $task->getFolder()->getWorkspace()->getId()));
        } catch (Throwable $error) {
            error_log('process run ' . $runId . ': ' . $error->getMessage());
        }
    }

    public function cancel(array $run): array
    {
        if (in_array($run['status'], ['active', 'blocked'], true)) {
            $run['status'] = 'cancelled';
            $run = $this->store->save($run);
        }

        return $run;
    }

    public function get(string $runId, string $workspaceId): array
    {
        try {
            $run = $this->store->get($runId, $workspaceId);
        } catch (Throwable $error) {
            throw new ValidationException(__('Unknown run.'), 'id', previous: $error);
        }
        if ($run['kind'] !== self::KIND) {
            throw new ValidationException(__('Unknown run.'), 'id');
        }

        return $run;
    }

    /** @return list<array<string, mixed>> the folder's runs, newest first */
    public function ofFolder(WorkFolderEntity $folder): array
    {
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $runs = $this->store->list(self::KIND, $workspaceId, (string) $folder->getId(), 20);
        usort($runs, static fn (array $left, array $right): int => $right['created_at'] <=> $left['created_at']);

        return array_map($this->view(...), $runs);
    }

    public function view(array $run): array
    {
        $payload = $run['payload'];

        return [
            'id' => $run['id'], 'status' => $run['status'], 'name' => $payload['name'],
            'process_id' => $payload['process_id'], 'folder_id' => $payload['folder_id'],
            'task_folder_id' => $payload['task_folder_id'], 'launcher_id' => $payload['launcher_id'],
            'nodes' => array_values($payload['nodes']), 'edges' => $payload['edges'],
            'steps' => (object) $payload['steps'], 'history' => array_slice($payload['history'], -50),
            'started_at' => $payload['started_at'], 'updated_at' => (int) $run['updated_at'],
        ];
    }

    /** The tasks of a run go in a project: the folder itself, or a project made for the run beneath it. */
    private function taskFolder(WorkFolderEntity $folder, string $name, UserEntity $launcher): WorkFolderEntity
    {
        if ($folder->getType() === WorkFolderType::PROJECT) {
            return $folder;
        }
        try {
            $workspace = $folder->getWorkspace();
            $project = $this->folderService->create(
                $workspace,
                WorkFolderType::PROJECT,
                $name,
                $launcher,
                parent: $folder,
            );
        } catch (Throwable $error) {
            $message = __('A process starts on a client or a project.');
            throw new ValidationException($message, 'folder_id', previous: $error);
        }
        // The client's routines hear the project a process opens, as one created by hand (27/10).
        $this->missionEvents?->folderCreated($project);

        return $project;
    }

    /** @return array{0: WorkFolderEntity, 1: WorkFolderEntity, 2: UserEntity} */
    private function context(array $run): array
    {
        $payload = $run['payload'];

        return [
            $this->folders->ofId(new Id($payload['folder_id'])),
            $this->folders->ofId(new Id($payload['task_folder_id'])),
            $this->users->ofId(new Id($payload['launcher_id'])),
        ];
    }

    /** @return array<string, string> the active steps whose block is over, with the arrow to follow */
    private function endedSteps(array $run, WorkFolderEntity $folder, WorkFolderEntity $taskFolder): array
    {
        $ended = [];
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            if ($step['status'] !== 'active') {
                continue;
            }
            $port = $this->steps->outcome($run['payload']['nodes'][$nodeId], $step, [$folder, $taskFolder]);
            if ($port !== null) {
                $ended[$nodeId] = $port;
            }
        }

        return $ended;
    }

    private function leave(
        array $run,
        string $nodeId,
        string $port,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        if (str_starts_with($port, '!')) {
            return $this->block($run, $nodeId, substr($port, 1), $taskFolder, $launcher);
        }
        $run['payload']['steps'][$nodeId]['status'] = 'done';
        $run['payload']['steps'][$nodeId]['port'] = $port;
        $run['payload']['steps'][$nodeId]['ended_at'] = time();
        $run['payload']['history'][] = ['node' => $nodeId, 'port' => $port, 'at' => time()];
        foreach ($run['payload']['edges'] as $edge) {
            if ($edge['from'] === $nodeId && $edge['port'] === $port) {
                $run = $this->activate($run, $edge['to'], $folder, $taskFolder, $launcher);
            }
        }

        return $run;
    }

    private function activate(
        array $run,
        string $nodeId,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $count = (int) ($run['payload']['steps'][$nodeId]['count'] ?? 0) + 1;
        $run['payload']['steps'][$nodeId] = ['status' => 'active', 'started_at' => time(), 'count' => $count];
        if ($count > self::MAX_REPEATS) {
            return $this->block($run, $nodeId, 'loop_limit', $taskFolder, $launcher);
        }
        $node = $run['payload']['nodes'][$nodeId];
        try {
            $started = $node['type'] === 'agent'
                ? $this->steps->start($run, $node, $folder, $launcher)
                : $this->steps->start($run, $node, $taskFolder, $launcher);
        } catch (RuntimeException $error) {
            return $this->block($run, $nodeId, $error->getMessage(), $taskFolder, $launcher);
        }
        $run['payload']['steps'][$nodeId] += $started;

        return $run;
    }

    /** The run stops on this step; whoever launched it hears why. */
    private function block(
        array $run,
        string $nodeId,
        string $reason,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $run['payload']['steps'][$nodeId]['status'] = 'blocked';
        $run['payload']['steps'][$nodeId]['reason'] = $reason;
        $run['payload']['history'][] = ['node' => $nodeId, 'port' => 'blocked', 'reason' => $reason, 'at' => time()];
        $name = $run['payload']['name'];
        $label = $run['payload']['nodes'][$nodeId]['label'];
        try {
            $line = static fn (): string => __('The process “:name” stopped at “:step”.', [
                ':name' => $name, ':step' => $label,
            ]);
            $this->steps->tell($launcher, $folder, $line);
        } catch (Throwable $error) {
            error_log('process blocked notice: ' . $error->getMessage());
        }

        return $run;
    }

    private static function status(array $run): string
    {
        $states = array_column($run['payload']['steps'], 'status');
        if (in_array('blocked', $states, true)) {
            return 'blocked';
        }

        return in_array('active', $states, true) ? 'active' : 'done';
    }
}
