<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\WorkFolderTaskObjectsApi;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A task is guarded by its own folder, not by the whole space (29/10). */
final class TaskFolderAccessTest extends TestCase
{
    public function testATaskIsCheckedAgainstItsFolder(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$task, $folder] = $this->task($workspace, $owner);
        $api = $this->api();

        $api->find($this->request($workspace, $owner, $task), $task, Permission::WORK_FOLDER_EDIT);

        self::assertSame($folder, $api->subject);
        self::assertSame(Permission::WORK_FOLDER_EDIT, $api->permission);
    }

    public function testThePersonGivenTheTaskOnlyNeedsToSeeTheFolderToUpdateIt(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        [$task] = $this->task($workspace, $owner);
        $task->setAssignee($colleague);
        $api = $this->api();

        $api->find($this->request($workspace, $colleague, $task), $task, Permission::WORK_FOLDER_EDIT, true);
        self::assertSame(Permission::WORK_FOLDER_READ, $api->permission);

        // Deleting it still needs the right to edit the folder.
        $api->find($this->request($workspace, $colleague, $task), $task, Permission::WORK_FOLDER_EDIT);
        self::assertSame(Permission::WORK_FOLDER_EDIT, $api->permission);
    }

    public function testSomeoneElseStillNeedsToEditTheFolder(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        [$task] = $this->task($workspace, $owner);
        $api = $this->api();

        $api->find($this->request($workspace, $colleague, $task), $task, Permission::WORK_FOLDER_EDIT, true);

        self::assertSame(Permission::WORK_FOLDER_EDIT, $api->permission);
    }

    /** @return array{WorkFolderTaskEntity,WorkFolderEntity} */
    private function task(WorkspaceEntity $workspace, UserEntity $owner): array
    {
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $owner);
        $document = Fixtures::document($workspace, $owner, 'Task page');

        return [new WorkFolderTaskEntity($folder, 'Send the list', $document, $owner), $folder];
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user, WorkFolderTaskEntity $task): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $task->getId());
    }

    private function api(): object
    {
        return new class extends WorkFolderTaskObjectsApi {
            public ?object $subject = null;
            public ?Permission $permission = null;

            public function find(
                ServerRequestInterface $request,
                WorkFolderTaskEntity $task,
                Permission $permission,
                bool $assigneeMayEdit = false,
            ): WorkFolderTaskEntity {
                $tasks = (new InMemoryWorkFolderTaskRepository())->add($task);

                return $assigneeMayEdit
                    ? $this->findTaskToUpdate($request, $tasks)
                    : $this->findTask($request, $tasks, $permission);
            }

            protected function denyUnlessWorkFolderGranted(
                Permission $permission,
                ServerRequestInterface $request,
                WorkspaceEntity|WorkFolderEntity|null $subject = null
            ): void {
                $this->permission = $permission;
                $this->subject = $subject;
            }
        };
    }
}
