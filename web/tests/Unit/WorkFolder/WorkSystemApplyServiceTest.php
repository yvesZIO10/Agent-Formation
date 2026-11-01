<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\ValueObjects\Visibility;
use InvalidArgumentException;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkSystems\CreateWorkSystemRequestHandler;
use Presentation\Validation\Validator;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderContactRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Application\WorkSystems\BlockRegistry;
use WorkFolder\Application\WorkSystems\WorkSystemApplyService;
use WorkFolder\Application\WorkSystems\WorkSystemBlueprintValidator;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkSystemApplyServiceTest extends TestCase
{
    public function testApplyBlueprintCreatesClientRootProjectsTasksItemsContactsAndDocuments(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$service, $folders, $tasks, $items, $contacts, $documents] = $this->service();

        $result = $service->apply($workspace, $user, $this->blueprint());
        $root = $folders->ofId(new \Shared\Domain\ValueObjects\Id($result['root_folder_id']));
        $projectFolders = iterator_to_array($folders->filterByType(WorkFolderType::PROJECT)->getIterator());
        $taskRows = iterator_to_array($tasks->getIterator());
        $itemRows = iterator_to_array($items->getIterator());
        $contactRows = iterator_to_array($contacts->getIterator());

        self::assertSame('work_system', $result['object']);
        self::assertSame(WorkFolderType::CLIENT, $root->getType());
        self::assertSame('Legal case system', $root->getName());
        self::assertCount(1, $projectFolders);
        self::assertSame($root, $projectFolders[0]->getParent());
        self::assertCount(2, $taskRows);
        self::assertCount(1, $itemRows);
        self::assertCount(1, $contactRows);
        self::assertSame(2, $documents->count());
        foreach ($documents as $document) {
            self::assertSame(Visibility::WORKSPACE, $document->getVisibility());
        }
        self::assertSame('work_system', $taskRows[0]->getMetadata()['source']);
        self::assertSame('intake_note', $itemRows[0]->getMetadata()['block_key']);
        self::assertSame('Client representative', $contactRows[0]->getRole());
    }

    public function testApplyingToAnExistingClientReusesThePhaseOfTheSameName(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$service, $folders, $tasks] = $this->service();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $user);
        $folders->add($client);
        $plan = fn (string $task) => ['title' => 'Mise à jour', 'blocks' => [
            ['key' => 'p', 'type' => 'phase', 'title' => 'Recette agent'],
            ['key' => 't', 'type' => 'task', 'title' => $task, 'parent_key' => 'p'],
        ]];

        $service->apply($workspace, $user, $plan('Vérifier la demande d’accord'), $client);
        $service->apply($workspace, $user, $plan('Relire les journaux'), $client);
        // Renvoyer une tâche existante ne la double pas.
        $again = $service->apply($workspace, $user, $plan('relire les journaux'), $client);

        self::assertCount(1, iterator_to_array($folders->filterByType(WorkFolderType::PROJECT)->getIterator()));
        self::assertCount(2, iterator_to_array($tasks->getIterator()));
        self::assertSame([], $again['created']['tasks']);
    }

    public function testSubPhasesBecomeSubfolders(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$service, $folders, $tasks] = $this->service();
        $plan = ['title' => 'Film', 'blocks' => [
            ['key' => 'production', 'type' => 'phase', 'title' => 'Production'],
            ['key' => 'shoot', 'type' => 'phase', 'title' => 'Shoot', 'parent_key' => 'production'],
            ['key' => 'day1', 'type' => 'phase', 'title' => 'Day 1', 'parent_key' => 'shoot'],
            ['key' => 't', 'type' => 'task', 'title' => 'Check focus', 'parent_key' => 'day1'],
        ]];

        $result = $service->apply($workspace, $user, $plan);
        $byName = [];
        foreach ($folders as $folder) {
            $byName[$folder->getName()] = $folder;
        }
        $task = iterator_to_array($tasks->getIterator())[0];

        self::assertSame($byName['Film'], $byName['Production']->getParent());
        self::assertSame($byName['Production'], $byName['Shoot']->getParent());
        self::assertSame($byName['Shoot'], $byName['Day 1']->getParent());
        self::assertSame($byName['Day 1'], $task->getFolder());
        self::assertSame($byName['Film'], $byName['Day 1']->getRootClient());
        self::assertCount(4, $result['created']['folders']);

        // Applied again to the client, the same branch is reused, not doubled.
        $service->apply($workspace, $user, $plan, $byName['Film']);
        self::assertCount(3, iterator_to_array($folders->filterByType(WorkFolderType::PROJECT)->getIterator()));
    }

    public function testApplyRejectsProjectAsRootFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$service] = $this->service();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Existing project', $user);

        $this->expectException(InvalidArgumentException::class);

        $service->apply($workspace, $user, $this->blueprint(), $project);
    }

    public function testCreateWorkSystemEndpointAppliesBlueprint(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$service, $folders] = $this->service();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new CreateWorkSystemRequestHandler(
            $validator,
            $folders,
            $service
        ))->handle(
            (new ServerRequest())
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withAttribute(UserEntity::class, $user)
                ->withParsedBody([
                    'blueprint' => $this->blueprint(),
                ])
        );

        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('work_system', $payload['object']);
        self::assertSame(2, count($payload['created']['tasks']));
    }

    /**
     * @return array{0:WorkSystemApplyService,1:InMemoryWorkFolderRepository,2:InMemoryWorkFolderTaskRepository,3:InMemoryWorkFolderItemRepository,4:InMemoryWorkFolderContactRepository,5:InMemoryLibraryItemRepository}
     */
    private function service(): array
    {
        $registry = new BlockRegistry();
        $folders = new InMemoryWorkFolderRepository();
        $tasks = new InMemoryWorkFolderTaskRepository();
        $items = new InMemoryWorkFolderItemRepository();
        $contacts = new InMemoryWorkFolderContactRepository();
        $documents = new InMemoryLibraryItemRepository();

        return [
            new WorkSystemApplyService(
                new WorkSystemBlueprintValidator($registry),
                $registry,
                new WorkFolderService($folders),
                $folders,
                $tasks,
                $items,
                $contacts,
                $documents,
                new EditorDocumentFormatter()
            ),
            $folders,
            $tasks,
            $items,
            $contacts,
            $documents,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function blueprint(): array
    {
        return [
            'title' => 'Legal case system',
            'summary' => 'Reusable legal case workspace.',
            'profile' => 'Jurist',
            'root' => [
                'type' => BlockRegistry::SYSTEM_ROOT,
                'name' => 'Legal case system',
                'summary' => 'Stable legal case context.',
            ],
            'blocks' => [
                [
                    'key' => 'intake',
                    'type' => BlockRegistry::PHASE,
                    'title' => 'Intake',
                    'description' => 'Collect initial facts.',
                ],
                [
                    'key' => 'collect_documents',
                    'type' => BlockRegistry::TASK,
                    'title' => 'Collect documents',
                    'description' => 'Ask for the core documents.',
                    'parent_key' => 'intake',
                ],
                [
                    'key' => 'document_checklist',
                    'type' => BlockRegistry::CHECKLIST,
                    'title' => 'Document checklist',
                    'items' => ['Contract', 'Timeline'],
                    'parent_key' => 'intake',
                ],
                [
                    'key' => 'intake_note',
                    'type' => BlockRegistry::NOTE,
                    'title' => 'Intake note',
                    'description' => 'Keep reusable context here.',
                    'parent_key' => 'intake',
                ],
                [
                    'key' => 'client_rep',
                    'type' => BlockRegistry::CONTACT_ROLE,
                    'title' => 'Client representative',
                    'description' => 'Primary person to identify.',
                ],
            ],
        ];
    }
}
