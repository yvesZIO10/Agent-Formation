<?php

declare(strict_types=1);

namespace Presentation\Services;

use Billing\Application\Services\CreditConsumption;
use DateTimeImmutable;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

/**
 * The « Tracking » of a team or a client (trou n°10): every folder below it, however deep, that the viewer can read.
 * One row per direct child with its open, late and this week's tasks and this month's credits against its budget;
 * the late and this week's tasks; and how many open tasks each person holds. Read by the page and by Agents.
 */
class FolderTracking
{
    // ponytail: one pass over all the subtree's open tasks; page them if a team ever holds thousands.
    private const LIST = 20;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks,
        private CreditConsumption $consumption,
        private WorkFolderAccessControl $access = new WorkFolderAccessControl(),
    ) {
    }

    /** @return array<string,mixed> */
    public function build(WorkFolderEntity $folder, UserEntity $viewer, ?DateTimeImmutable $now = null): array
    {
        $today = ($now ?? new DateTimeImmutable())->setTime(0, 0);
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $readable = $this->readable($folder, $viewer, $workspaceId);
        [$rows, $rowOf] = $this->rows($folder, $readable, $workspaceId);
        [$rows, $late, $week, $people] = $this->tally($rows, $rowOf, $readable, $today);
        [$rows, $credits] = $this->credits($rows, $rowOf, $readable, $workspaceId, $today);

        return [
            'rows' => array_values($rows),
            'totals' => [
                'open' => array_sum(array_column($people, 'open')),
                'late' => count($late),
                'week' => count($week),
                'credits' => round($credits, 2),
            ],
            'late' => $this->list($late),
            'week' => $this->list($week),
            'people' => $people,
        ];
    }

    /**
     * One row per readable direct child, and which row each readable folder below belongs to.
     *
     * @param array<string,WorkFolderEntity> $readable
     * @return array{0:array<string,array<string,mixed>>,1:array<string,string>}
     */
    private function rows(WorkFolderEntity $folder, array $readable, string $workspaceId): array
    {
        $rows = [];
        $rowOf = [];
        foreach ($readable as $child) {
            if ($child->getParent()?->getId()->equals($folder->getId()) !== true) {
                continue;
            }
            $childId = (string) $child->getId();
            $rows[$childId] = $this->row($child);
            foreach ($this->consumption->folderTree($workspaceId, $childId) as $folderId) {
                $rowOf[$folderId] = $childId;
            }
        }

        return [$rows, $rowOf];
    }

    /**
     * The open tasks: counted on their row, listed when late or due within seven days, and per person.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,string> $rowOf
     * @param array<string,WorkFolderEntity> $readable
     * @return array{0:array<string,array>,1:list<WorkFolderTaskEntity>,2:list<WorkFolderTaskEntity>,3:list<array>}
     */
    private function tally(array $rows, array $rowOf, array $readable, DateTimeImmutable $today): array
    {
        $weekEnd = $today->modify('+7 days');
        $lists = ['late' => [], 'week' => [], 'later' => []];
        $people = [];
        foreach ($this->tasks->filterByFolders(array_values($readable))->open() as $task) {
            $due = $task->getDueAt();
            $when = match (true) {
                $due !== null && $due < $today => 'late',
                $due !== null && $due < $weekEnd => 'week',
                default => 'later',
            };
            $lists[$when][] = $task;
            $row = $rowOf[(string) $task->getFolder()->getId()] ?? null;
            if ($row !== null) {
                $rows[$row]['open']++;
                $rows[$row][$when] = ($rows[$row][$when] ?? 0) + 1;
            }
            $person = $this->person($task);
            $people[$person['id']] ??= $person + ['open' => 0, 'late' => 0];
            $people[$person['id']]['open']++;
            $people[$person['id']]['late'] += (int) ($when === 'late');
        }
        foreach ($rows as $rowId => $row) {
            unset($rows[$rowId]['later']);
        }
        usort($people, static fn (array $left, array $right): int
            => [$right['late'], $right['open']] <=> [$left['late'], $left['open']]);

        return [$rows, $lists['late'], $lists['week'], $people];
    }

    /**
     * This month's credits spent in the readable folders, in total and on each row.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,string> $rowOf
     * @param array<string,WorkFolderEntity> $readable
     * @return array{0:array<string,array<string,mixed>>,1:float}
     */
    private function credits(
        array $rows,
        array $rowOf,
        array $readable,
        string $workspaceId,
        DateTimeImmutable $today,
    ): array {
        $total = 0.0;
        foreach ($this->consumption->entries($workspaceId, $today->modify('first day of this month')) as $entry) {
            $entryFolder = (string) ($entry['folder_id'] ?? '');
            if (!isset($readable[$entryFolder])) {
                continue;
            }
            $total += $entry['credits'];
            if (isset($rowOf[$entryFolder])) {
                $rows[$rowOf[$entryFolder]]['credits'] += $entry['credits'];
            }
        }

        return [$rows, $total];
    }

    /** @return array<string,WorkFolderEntity> the folder and those below it the viewer can read, by id */
    private function readable(WorkFolderEntity $folder, UserEntity $viewer, string $workspaceId): array
    {
        $tree = array_flip($this->consumption->folderTree($workspaceId, (string) $folder->getId()));
        $readable = [];
        foreach ($this->folders->filterByWorkspace($folder->getWorkspace())->filterNotTrashed() as $candidate) {
            $candidateId = (string) $candidate->getId();
            $canRead = isset($tree[$candidateId])
                && $this->access->isGranted(Permission::WORK_FOLDER_READ, $viewer, $candidate);
            if ($canRead) {
                $readable[$candidateId] = $candidate;
            }
        }

        return $readable;
    }

    /** @return array<string,mixed> */
    private function row(WorkFolderEntity $child): array
    {
        return [
            'id' => (string) $child->getId(),
            'name' => $child->getName(),
            'type' => $child->getType()->value,
            'open' => 0,
            'late' => 0,
            'week' => 0,
            'credits' => 0.0,
            'budget' => $child->getMonthlyCreditBudget(),
        ];
    }

    /** @return array{id:string,name:string} */
    private function person(WorkFolderTaskEntity $task): array
    {
        $assignee = $task->getAssignee();
        if ($assignee === null) {
            return ['id' => '', 'name' => ''];
        }

        return [
            'id' => (string) $assignee->getId(),
            'name' => trim($assignee->getFirstName()->value . ' ' . $assignee->getLastName()->value),
        ];
    }

    /**
     * @param list<WorkFolderTaskEntity> $tasks
     * @return list<array<string,mixed>> the earliest due first
     */
    private function list(array $tasks): array
    {
        usort($tasks, static fn (WorkFolderTaskEntity $left, WorkFolderTaskEntity $right): int
            => $left->getDueAt()?->getTimestamp() <=> $right->getDueAt()?->getTimestamp());

        return array_map(fn (WorkFolderTaskEntity $task): array => [
            'id' => (string) $task->getId(),
            'title' => $task->getTitle(),
            'due_at' => $task->getDueAt()?->getTimestamp(),
            'priority' => $task->getPriority()->value,
            'folder_id' => (string) $task->getFolder()->getId(),
            'folder_name' => $task->getFolder()->getName(),
            'assignee' => $this->person($task)['name'],
        ], array_slice($tasks, 0, self::LIST));
    }
}
