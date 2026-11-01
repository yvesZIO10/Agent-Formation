<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentMergeService;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Url;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use ArrayIterator;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Editor\UpdateEditorDocumentRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\CreateWorkFolderRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\DeleteWorkFolderRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Items\CreateWorkFolderItemRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Items\ListWorkFolderItemsRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Items\UpdateWorkFolderItemRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Links\CreateWorkFolderLinkRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Links\ListWorkFolderLinksRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Links\UpdateWorkFolderLinkRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\ListWorkFolderChildrenRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\UpdateWorkFolderRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\CreateWorkFolderTaskLinkRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\CreateWorkFolderTaskRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\DeleteWorkFolderTaskRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\ListWorkFolderTasksRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\ListWorkFolderTaskLinksRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\ReadWorkFolderTaskRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\ReorderWorkFolderTaskRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\UpdateWorkFolderTaskRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Works\CreateWorkFolderWorkRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Works\DeleteWorkFolderWorkRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Works\ListWorkFolderWorksRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Works\UpdateWorkFolderWorkRequestHandler;
use Presentation\RequestHandlers\App\EditorView;
use Presentation\Response\ViewResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderLinkResolver;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkFolderApiTest extends TestCase
{
    public function testCreateClientFolderStoresNativeClientProfile(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folders = new InMemoryWorkFolderRepository();

        $response = (new CreateWorkFolderRequestHandler(
            $this->validator(),
            $folders,
            new WorkFolderService($folders)
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'type' => 'client',
                'name' => 'Acme',
                'summary' => 'Client stable context.',
                'industry' => 'Consulting',
                'website' => 'https://acme.example',
                'primary_need' => 'Produce client-ready strategy briefs faster.',
            ])
        );
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $folder = $folders->ofId(new Id($payload['id']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('client', $payload['type']);
        self::assertSame('Acme', $payload['name']);
        self::assertSame('Consulting', $payload['client_profile']['industry']);
        self::assertSame('https://acme.example', $payload['client_profile']['website']);
        self::assertSame('Produce client-ready strategy briefs faster.', $payload['client_profile']['primary_need']);
        self::assertSame('Consulting', $folder->getClientIndustry());
        self::assertSame('https://acme.example', $folder->getClientWebsite());
        self::assertSame('Produce client-ready strategy briefs faster.', $folder->getClientPrimaryNeed());
    }

    public function testCreateRootProjectFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderEntity $folder): bool =>
                    $folder->getType() === WorkFolderType::PROJECT
                    && $folder->getParent() === null
                    && $folder->getName() === 'Internal launch'
            ))
            ->willReturnSelf();
        $folders->expects(self::once())->method('flush');

        $response = (new CreateWorkFolderRequestHandler(
            $this->validator(),
            $folders,
            new WorkFolderService($folders)
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'type' => 'project',
                'name' => 'Internal launch',
                'summary' => 'Company project.',
            ])
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('"type":"project"', (string) $response->getBody());
        self::assertStringContainsString('Internal launch', (string) $response->getBody());
    }

    public function testCreateSystemFolderIsRejected(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->expects(self::never())->method('add');

        $this->expectException(ValidationException::class);

        (new CreateWorkFolderRequestHandler(
            $this->validator(),
            $folders,
            new WorkFolderService($folders)
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'type' => 'system',
                'name' => 'Legacy system',
            ])
        );
    }

    public function testCreateProjectUnderClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $clientFolder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($clientFolder->getId())))
            ->willReturn($clientFolder);
        $folders
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderEntity $folder): bool =>
                    $folder->getType() === WorkFolderType::PROJECT
                    && $folder->getParent() === $clientFolder
                    && $folder->getName() === 'Website rebuild'
            ))
            ->willReturnSelf();
        $folders->expects(self::once())->method('flush');

        $response = (new CreateWorkFolderRequestHandler(
            $this->validator(),
            $folders,
            new WorkFolderService($folders)
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'type' => 'project',
                'name' => 'Website rebuild',
                'summary' => 'Refresh the client site.',
                'parent_id' => (string) $clientFolder->getId(),
            ])
        );

        self::assertSame(201, $response->getStatusCode());
    }

    public function testUpdateClientFolderProfileUpdatesNativeProfile(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user))
            ->setSummary('Old client context.')
            ->setClientIndustry('Old activity')
            ->setClientWebsite('https://old.example');

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($folder->getId())))
            ->willReturn($folder);
        $folders->expects(self::once())->method('flush');

        $response = (new UpdateWorkFolderRequestHandler(
            $this->validator(),
            $folders
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $folder->getId())
                ->withParsedBody([
                    'name' => 'ADS Conseil',
                    'summary' => 'Client stratégique avec contexte stable.',
                    'industry' => 'Conseil',
                    'website' => 'https://ads.example',
                    'primary_need' => 'Clarifier les besoins avant chaque production IA.',
                    'status' => 'active',
                ])
        );
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ADS Conseil', $folder->getName());
        self::assertSame('Conseil', $folder->getClientIndustry());
        self::assertSame('https://ads.example', $folder->getClientWebsite());
        self::assertSame('Clarifier les besoins avant chaque production IA.', $folder->getClientPrimaryNeed());
        self::assertSame('Client stratégique avec contexte stable.', $folder->getSummary());
        self::assertSame('Conseil', $payload['client_profile']['industry']);
        self::assertSame('https://ads.example', $payload['client_profile']['website']);
        self::assertSame('Clarifier les besoins avant chaque production IA.', $payload['client_profile']['primary_need']);
    }

    public function testUpdateProjectFolderContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user))
            ->setSummary('Ancien brief.');

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($project->getId())))
            ->willReturn($project);
        $folders->expects(self::once())->method('flush');

        $response = (new UpdateWorkFolderRequestHandler(
            $this->validator(),
            $folders
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $project->getId())
                ->withParsedBody([
                    'name' => 'Site web public',
                    'summary' => 'Refondre le site avec une page d’accueil claire.',
                    'status' => 'active',
                ])
        );
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Site web public', $project->getName());
        self::assertSame('Refondre le site avec une page d’accueil claire.', $project->getSummary());
        self::assertSame('project', $payload['type']);
        self::assertSame('Site web public', $payload['name']);
        self::assertSame('Refondre le site avec une page d’accueil claire.', $payload['summary']);
        self::assertNull($payload['client_profile']);
    }

    public function testCreateProjectRejectsParentFromAnotherWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $externalParent = new WorkFolderEntity($otherWorkspace, WorkFolderType::CLIENT, 'External', $user);

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($externalParent);
        $folders->expects(self::never())->method('add');

        $this->expectException(ValidationException::class);

        (new CreateWorkFolderRequestHandler(
            $this->validator(),
            $folders,
            new WorkFolderService($folders)
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'type' => 'project',
                'name' => 'External work',
                'parent_id' => (string) $externalParent->getId(),
            ])
        );
    }

    public function testListChildrenReturnsProjectsForClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $clientFolder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $project->setParent($clientFolder);

        $children = $this->createMock(WorkFolderRepositoryInterface::class);
        $children->expects(self::once())->method('filterNotTrashed')->willReturnSelf();
        $children->expects(self::once())->method('sortByCreated')->with(SortDirection::DESC)->willReturnSelf();
        $children->expects(self::once())->method('setMaxResults')->willReturnSelf();
        $children->expects(self::once())->method('getIterator')->willReturn(new ArrayIterator([$project]));

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($clientFolder);
        $folders
            ->expects(self::once())
            ->method('filterByParent')
            ->with($clientFolder)
            ->willReturn($children);

        $response = (new ListWorkFolderChildrenRequestHandler($folders))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $clientFolder->getId())
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Website rebuild', (string) $response->getBody());
    }

    public function testListItemsEndpointResolvesFolderFromChildApi(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $items->expects(self::once())->method('setMaxResults')->willReturnSelf();
        $items->expects(self::once())->method('recentFirst')->willReturn(new ArrayIterator([]));

        $response = (new ListWorkFolderItemsRequestHandler(
            $this->folderRepo($folder),
            $items
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withQueryParams(['limit' => '100'])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"data":[]', (string) $response->getBody());
    }

    public function testWorkFolderItemBodyIsStoredAsReadablePlainText(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'ADS', $user);
        $item = new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Synthese', $user);

        $item->setBody(<<<'TEXT'
# Synthese
Presentation d'une opportunite.

## Points importants
* **Cible :** salaries et independants.
* **Objectif :** generer des revenus complementaires.

## Questions ouvertes
* Quelle solution recommander ?
TEXT);

        self::assertSame(<<<'TEXT'
Synthese
Presentation d'une opportunite.

Points importants
- Cible : salaries et independants.
- Objectif : generer des revenus complementaires.

Questions ouvertes
- Quelle solution recommander ?
TEXT, $item->getBody());
    }

    public function testCreateWorkFolderItemRejectsClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->expects(self::never())->method('add');

        $this->expectException(ValidationException::class);

        (new CreateWorkFolderItemRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $items
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'type' => 'note',
                    'title' => 'Client note',
                    'body' => 'Should stay out of client folders.',
                ])
        );
    }

    public function testCreateWorkFolderItemAllowsProjectFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user);
        $items = new InMemoryWorkFolderItemRepository();

        $response = (new CreateWorkFolderItemRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $items
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'type' => 'note',
                    'title' => 'Brief projet',
                    'body' => 'Decision utile pour le projet.',
                ])
        );

        $rows = iterator_to_array($items->getIterator());

        self::assertSame(201, $response->getStatusCode());
        self::assertCount(1, $rows);
        self::assertSame('Brief projet', $rows[0]->getTitle());
    }

    public function testUpdateWorkFolderItemRejectsClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->expects(self::never())->method('ofId');
        $items->expects(self::never())->method('flush');

        $this->expectException(ValidationException::class);

        (new UpdateWorkFolderItemRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $items
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withAttribute('id', (string) new Id())
                ->withParsedBody(['title' => 'Updated client note'])
        );
    }

    public function testUpdateWorkFolderItemAllowsProjectFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user);
        $item = new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Old brief', $user);
        $items = (new InMemoryWorkFolderItemRepository())->add($item);

        $response = (new UpdateWorkFolderItemRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $items
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withAttribute('id', (string) $item->getId())
                ->withParsedBody([
                    'title' => 'Brief projet mis a jour',
                    'body' => 'Nouvelle decision projet.',
                ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Brief projet mis a jour', $item->getTitle());
        self::assertStringContainsString('Brief projet mis a jour', (string) $response->getBody());
    }

    public function testListLinksEndpointResolvesFolderFromChildApi(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterFolderLevel')->willReturnSelf();
        $links->expects(self::once())->method('setMaxResults')->willReturnSelf();
        $links->expects(self::once())->method('recentFirst')->willReturn(new ArrayIterator([]));

        $response = (new ListWorkFolderLinksRequestHandler(
            $this->folderRepo($folder),
            $links,
            $this->linkResolver()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withQueryParams(['limit' => '100'])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"data":[]', (string) $response->getBody());
    }

    public function testWorkFolderLinkResolverOpensLibraryDocumentTarget(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Brand brief');
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, $document->getId(), $user);

        $libraryItems = $this->createMock(LibraryItemRepositoryInterface::class);
        $libraryItems->expects(self::once())->method('ofId')->with($document->getId())->willReturn($document);

        $resolver = new WorkFolderLinkResolver(
            $libraryItems,
            $this->dataUnits(),
            $this->assistants()
        );

        $resolved = $resolver->resolve($link, $user);

        self::assertSame('/app/editor/' . (string) $document->getId(), $resolved['href']);
        self::assertSame('document', $resolved['object']);
    }

    public function testCreateFolderLibraryLinkValidatesWorkspaceResource(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $resource = Fixtures::document($workspace, $user, 'Brand brief');

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterFolderLevel')->willReturnSelf();
        $links
            ->expects(self::once())
            ->method('filterByResource')
            ->with(WorkFolderLinkType::LIBRARY_ITEM, self::isInstanceOf(Id::class))
            ->willReturnSelf();
        $links->expects(self::once())->method('count')->willReturn(0);
        $links
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderLinkEntity $link): bool =>
                    $link->getFolder() === $folder
                    && $link->getTask() === null
                    && $link->getType() === WorkFolderLinkType::LIBRARY_ITEM
                    && $link->getResourceId()->equals($resource->getId())
                    && $link->getTitle() === 'Brand brief'
                    && $link->getMetadata() === [
                        'resource_object' => 'document',
                        'resource_href' => '/app/editor/' . (string) $resource->getId(),
                    ]
            ))
            ->willReturnSelf();
        $links->expects(self::once())->method('flush');

        $response = (new CreateWorkFolderLinkRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $links,
            (new InMemoryLibraryItemRepository())->add($resource),
            $this->dataUnits(),
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'type' => 'library_item',
                    'resource_id' => (string) $resource->getId(),
                    'title' => 'Brand brief',
                    'metadata' => [
                        'resource_object' => 'document',
                        'resource_href' => '/app/editor/' . (string) $resource->getId(),
                    ],
                ])
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('Brand brief', (string) $response->getBody());
        self::assertStringContainsString('resource_href', (string) $response->getBody());
    }

    public function testCreateFolderSourceLinkValidatesDataUnitAndStoresMetadata(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $source = (new LinkUnitEntity(new Url('https://example.com/brief')))->setOwner($workspace, $user);

        $libraryItems = $this->createMock(LibraryItemRepositoryInterface::class);
        $libraryItems->expects(self::never())->method('ofId');

        $dataUnits = $this->createMock(DataUnitRepositoryInterface::class);
        $dataUnits
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($source->getId())))
            ->willReturn($source);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterFolderLevel')->willReturnSelf();
        $links
            ->expects(self::once())
            ->method('filterByResource')
            ->with(WorkFolderLinkType::SOURCE, self::isInstanceOf(Id::class))
            ->willReturnSelf();
        $links->expects(self::once())->method('count')->willReturn(0);
        $links
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderLinkEntity $link): bool =>
                    $link->getFolder() === $folder
                    && $link->getTask() === null
                    && $link->getType() === WorkFolderLinkType::SOURCE
                    && $link->getResourceId()->equals($source->getId())
                    && $link->getMetadata() === [
                        'resource_object' => 'link_unit',
                        'resource_href' => 'https://example.com/brief',
                        'source_url' => 'https://example.com/brief',
                    ]
            ))
            ->willReturnSelf();
        $links->expects(self::once())->method('flush');

        $response = (new CreateWorkFolderLinkRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $links,
            $libraryItems,
            $dataUnits,
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'type' => 'source',
                    'resource_id' => (string) $source->getId(),
                    'title' => 'Source brief',
                    'metadata' => [
                        'resource_object' => 'link_unit',
                        'resource_href' => 'https://example.com/brief',
                        'source_url' => 'https://example.com/brief',
                    ],
                ])
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('link_unit', (string) $response->getBody());
    }

    public function testCreateFolderLibraryLinkRejectsCrossWorkspaceResource(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $externalResource = Fixtures::document($otherWorkspace, $user, 'External brief');

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::never())->method('filterByFolder');
        $links->expects(self::never())->method('add');

        $this->expectException(ValidationException::class);

        (new CreateWorkFolderLinkRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $links,
            (new InMemoryLibraryItemRepository())->add($externalResource),
            $this->dataUnits(),
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'type' => 'library_item',
                    'resource_id' => (string) $externalResource->getId(),
                    'title' => 'External brief',
                ])
        );
    }

    public function testColleagueCannotLinkOwnersPrivateLibraryItem(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $private = Fixtures::document($workspace, $owner, 'Private brief');
        $private->setVisibility(Visibility::PRIVATE);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::never())->method('filterByFolder');
        $links->expects(self::never())->method('add');
        $links->expects(self::never())->method('flush');

        try {
            (new CreateWorkFolderLinkRequestHandler(
                $this->validator(),
                $this->folderRepo($folder),
                $links,
                (new InMemoryLibraryItemRepository())->add($private),
                $this->dataUnits(),
                $this->assistants()
            ))->handle(
                $this->request($workspace, $colleague)
                    ->withAttribute('folder_id', (string) $folder->getId())
                    ->withParsedBody([
                        'type' => 'library_item',
                        'resource_id' => (string) $private->getId(),
                    ])
            );
            self::fail('A colleague must not link an owner-only resource.');
        } catch (ValidationException $error) {
            self::assertSame('resource_id', $error->getParam());
            self::assertSame('Linked object was not found.', $error->getMessage());
        }
    }

    public function testLinkResolverDoesNotLeakPrivateResourceToColleagueOrGlobalContext(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $private = Fixtures::document($workspace, $owner, 'Secret launch');
        $private->setVisibility(Visibility::PRIVATE);
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $private->getId(),
            $owner
        );

        $libraryItems = $this->createStub(LibraryItemRepositoryInterface::class);
        $libraryItems->method('ofId')->willReturn($private);
        $resolver = new WorkFolderLinkResolver(
            $libraryItems,
            $this->dataUnits(),
            $this->assistants()
        );

        $ownerResult = $resolver->resolve($link, $owner);
        $colleagueResult = $resolver->resolve($link, $colleague);
        $globalResult = $resolver->resolve($link);

        $missingRepo = $this->createStub(LibraryItemRepositoryInterface::class);
        $missingRepo->method('ofId')->willThrowException(
            new \Ai\Domain\Exceptions\LibraryItemNotFoundException($private->getId())
        );
        $missingResult = (new WorkFolderLinkResolver(
            $missingRepo,
            $this->dataUnits(),
            $this->assistants()
        ))->resolve($link, $colleague);

        self::assertTrue($ownerResult['is_available']);
        self::assertSame('Secret launch', $ownerResult['title']);
        foreach ([$colleagueResult, $globalResult] as $denied) {
            self::assertFalse($denied['is_available']);
            self::assertNull($denied['href']);
            self::assertNull($denied['title']);
            self::assertSame('unavailable', $denied['unavailable_reason']);
        }
        self::assertSame($colleagueResult, $missingResult);

        $private->setVisibility(Visibility::WORKSPACE);
        $sharedResult = $resolver->resolve($link, $colleague);
        self::assertTrue($sharedResult['is_available']);
        self::assertSame('Secret launch', $sharedResult['title']);

        // Publiée dans Explorer : lisible par tout compte, choix de l'auteur.
        $private->setVisibility(Visibility::PUBLIC);
        self::assertTrue($resolver->resolve($link)['is_available']);
        self::assertTrue($resolver->resolve($link, $colleague)['is_available']);
    }

    public function testListLinksEndpointRedactsUnavailablePrivateTarget(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $private = Fixtures::document($workspace, $owner, 'PRIVATE-RESOURCE-TITLE');
        $private->setVisibility(Visibility::PRIVATE);
        $link = (new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $private->getId(),
            $owner
        ))
            ->setTitle('PRIVATE-LINK-TITLE')
            ->setMetadata(['secret' => 'PRIVATE-LINK-METADATA']);
        $libraryItems = $this->createStub(LibraryItemRepositoryInterface::class);
        $libraryItems->method('ofId')->willReturn($private);

        $response = (new ListWorkFolderLinksRequestHandler(
            $this->folderRepo($folder),
            (new InMemoryWorkFolderLinkRepository())->add($link),
            new WorkFolderLinkResolver(
                $libraryItems,
                $this->dataUnits(),
                $this->assistants()
            )
        ))->handle(
            $this->request($workspace, $colleague)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withQueryParams(['limit' => '100'])
        );

        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $serialized = json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload['data']);
        self::assertFalse($payload['data'][0]['is_available']);
        self::assertNull($payload['data'][0]['resource_id']);
        self::assertNull($payload['data'][0]['title']);
        self::assertSame([], $payload['data'][0]['metadata']);
        self::assertStringNotContainsString((string) $private->getId(), $serialized);
        self::assertStringNotContainsString('PRIVATE-RESOURCE-TITLE', $serialized);
        self::assertStringNotContainsString('PRIVATE-LINK-TITLE', $serialized);
        self::assertStringNotContainsString('PRIVATE-LINK-METADATA', $serialized);
    }

    public function testListTasksEndpointRedactsPrivateLegacyTaskDocument(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $document = Fixtures::document($workspace, $owner, 'PRIVATE-LEGACY-TASK-DOCUMENT');
        $document->setVisibility(Visibility::PRIVATE);
        $task = new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner);

        $response = (new ListWorkFolderTasksRequestHandler(
            $this->folderRepo($folder),
            (new InMemoryWorkFolderTaskRepository())->add($task)
        ))->handle(
            $this->request($workspace, $colleague)
                ->withAttribute('folder_id', (string) $folder->getId())
        );

        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $serialized = json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload['data']);
        self::assertSame('Visible project task', $payload['data'][0]['title']);
        self::assertNull($payload['data'][0]['document_id']);
        self::assertNull($payload['data'][0]['document_href']);
        self::assertStringNotContainsString((string) $document->getId(), $serialized);
        self::assertStringNotContainsString('PRIVATE-LEGACY-TASK-DOCUMENT', $serialized);
    }

    public function testColleagueCannotRenamePrivateLegacyTaskDocument(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $document = Fixtures::document($workspace, $owner, 'Owner-only document');
        $document->setVisibility(Visibility::PRIVATE);
        $task = new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);
        $tasks->expects(self::never())->method('flush');

        try {
            (new UpdateWorkFolderTaskRequestHandler(
                $this->validator(),
                $tasks
            ))->handle(
                $this->request($workspace, $colleague)
                    ->withAttribute('id', (string) $task->getId())
                    ->withParsedBody(['title' => 'Attacker rename'])
            );
            self::fail('A colleague must not rename an owner-private task document.');
        } catch (NotFoundException $error) {
            self::assertSame('id', $error->param);
            self::assertSame('Visible project task', $task->getTitle());
            self::assertSame('Owner-only document', $document->getTitle()->value);
        }
    }

    public function testColleagueCannotRetargetLinkToOwnersPrivateLibraryItem(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $shared = Fixtures::document($workspace, $owner, 'Shared brief');
        $shared->setVisibility(Visibility::WORKSPACE);
        $private = Fixtures::document($workspace, $owner, 'Private brief');
        $private->setVisibility(Visibility::PRIVATE);
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $shared->getId(),
            $owner
        );

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('ofId')->willReturn($link);
        $links->expects(self::never())->method('flush');

        try {
            (new UpdateWorkFolderLinkRequestHandler(
                $this->validator(),
                $this->folderRepo($folder),
                $links,
                (new InMemoryLibraryItemRepository())
                    ->add($shared)
                    ->add($private),
                $this->dataUnits(),
                $this->assistants()
            ))->handle(
                $this->request($workspace, $colleague)
                    ->withAttribute('folder_id', (string) $folder->getId())
                    ->withAttribute('id', (string) $link->getId())
                    ->withParsedBody([
                        'resource_id' => (string) $private->getId(),
                    ])
            );
            self::fail('A link must not be retargeted to an owner-only resource.');
        } catch (ValidationException $error) {
            self::assertSame('resource_id', $error->getParam());
            self::assertTrue($link->getResourceId()->equals($shared->getId()));
        }
    }

    public function testUpdateFolderLibraryLinkRejectsCrossWorkspaceResource(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $resource = Fixtures::document($workspace, $user, 'Brand brief');
        $externalResource = Fixtures::document($otherWorkspace, $user, 'External brief');
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, $resource->getId(), $user);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('ofId')->with(self::isInstanceOf(Id::class))->willReturn($link);
        $links->expects(self::never())->method('flush');

        $this->expectException(ValidationException::class);

        (new UpdateWorkFolderLinkRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $links,
            (new InMemoryLibraryItemRepository())->add($resource)->add($externalResource),
            $this->dataUnits(),
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withAttribute('id', (string) $link->getId())
                ->withParsedBody([
                    'resource_id' => (string) $externalResource->getId(),
                ])
        );
    }

    public function testLegacyWorksApiIsNotRouted(): void
    {
        $legacyHandlers = [
            CreateWorkFolderWorkRequestHandler::class,
            DeleteWorkFolderWorkRequestHandler::class,
            ListWorkFolderWorksRequestHandler::class,
            UpdateWorkFolderWorkRequestHandler::class,
        ];

        foreach ($legacyHandlers as $handler) {
            self::assertSame([], (new \ReflectionClass($handler))->getAttributes(Route::class), $handler);
        }
    }

    public function testProjectTaskDocumentJourneyUsesCanonicalTasks(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $folders = new InMemoryWorkFolderRepository();
        $service = new WorkFolderService($folders);
        $client = $service->create(
            $workspace,
            WorkFolderType::CLIENT,
            'ADS',
            $user,
            'Client profile context.',
            flush: false
        );

        $projectResponse = (new CreateWorkFolderRequestHandler(
            $this->validator(),
            $folders,
            $service
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'type' => 'project',
                'name' => 'Site web',
                'summary' => 'Projet de refonte du site.',
                'parent_id' => (string) $client->getId(),
            ])
        );

        $projectPayload = json_decode((string) $projectResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $project = $folders->ofId(new Id($projectPayload['id']));
        self::assertSame(201, $projectResponse->getStatusCode());
        self::assertSame('project', $projectPayload['type']);
        self::assertSame((string) $client->getId(), $projectPayload['parent']['id']);

        $tasks = new InMemoryWorkFolderTaskRepository();
        $documents = new InMemoryLibraryItemRepository();
        $links = new InMemoryWorkFolderLinkRepository();

        $taskResponse = (new CreateWorkFolderTaskRequestHandler(
            $this->validator(),
            $folders,
            $tasks,
            $documents,
            new EditorDocumentFormatter()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $project->getId())
                ->withParsedBody([
                    'title' => 'Préparer la page d’accueil',
                    'description' => 'Rassembler les notes et produire le brouillon.',
                    'priority' => 'urgent',
                    'due_at' => '2026-06-18',
                    'sort_order' => 4,
                ])
        );

        $taskPayload = json_decode((string) $taskResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $task = $tasks->ofId(new Id($taskPayload['id']));
        $document = $documents->ofId(new Id($taskPayload['document_id']));

        self::assertSame(201, $taskResponse->getStatusCode());
        self::assertSame('work_folder_task', $taskPayload['object']);
        self::assertSame('/app/editor/' . (string) $document->getId(), $taskPayload['document_href']);
        self::assertSame((string) $project->getId(), $document->getMeta('work_folder_id'));
        self::assertSame((string) $client->getId(), $document->getMeta('work_folder_parent_id'));
        self::assertSame((string) $task->getId(), $document->getMeta('work_folder_task_id'));
        self::assertSame('Préparer la page d’accueil', $document->getTitle()->value);

        $listResponse = (new ListWorkFolderTasksRequestHandler($folders, $tasks))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $project->getId())
                ->withQueryParams(['open' => '1', 'limit' => '10'])
        );
        $listPayload = json_decode((string) $listResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $listPayload['data']);
        self::assertSame((string) $task->getId(), $listPayload['data'][0]['id']);

        $brief = Fixtures::document($workspace, $user, 'Brief client');
        $documents->add($brief);
        $resourceId = $brief->getId();
        $linkResponse = (new CreateWorkFolderTaskLinkRequestHandler(
            $this->validator(),
            $tasks,
            $links,
            $documents,
            $this->dataUnits(),
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody([
                    'type' => 'library_item',
                    'resource_id' => (string) $resourceId,
                    'title' => 'Brief client',
                ])
        );
        self::assertSame(201, $linkResponse->getStatusCode());

        $taskLinksResponse = (new ListWorkFolderTaskLinksRequestHandler($tasks, $links, $this->linkResolver()))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withQueryParams(['limit' => '10'])
        );
        $taskLinksPayload = json_decode((string) $taskLinksResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $taskLinksPayload['data']);
        self::assertSame('Brief client', $taskLinksPayload['data'][0]['title']);

        $folderLinksResponse = (new ListWorkFolderLinksRequestHandler($folders, $links, $this->linkResolver()))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $project->getId())
                ->withQueryParams(['limit' => '10'])
        );
        $folderLinksPayload = json_decode((string) $folderLinksResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $folderLinksPayload['data']);

        $doneResponse = (new UpdateWorkFolderTaskRequestHandler($this->validator(), $tasks))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody(['status' => WorkFolderTaskStatus::DONE->value])
        );
        $donePayload = json_decode((string) $doneResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $doneResponse->getStatusCode());
        self::assertNotNull($donePayload['completed_at']);

        $reopenedResponse = (new UpdateWorkFolderTaskRequestHandler($this->validator(), $tasks))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody(['status' => WorkFolderTaskStatus::TODO->value])
        );
        $reopenedPayload = json_decode((string) $reopenedResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $reopenedResponse->getStatusCode());
        self::assertNull($reopenedPayload['completed_at']);

        $readResponse = (new ReadWorkFolderTaskRequestHandler($tasks))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $task->getId())
        );
        $readPayload = json_decode((string) $readResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('/app/editor/' . (string) $document->getId(), $readPayload['document_href']);

        $editorDispatcher = $this->createMock(\Shared\Infrastructure\CommandBus\Dispatcher::class);
        $editorDispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(\Ai\Application\Commands\ReadLibraryItemCommand::class))
            ->willReturn($document);

        $registry = $this->getMockBuilder(ModelRegistry::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['offsetGet'])
            ->getMock();
        $registry
            ->expects(self::once())
            ->method('offsetGet')
            ->with('directory')
            ->willReturn([]);

        $editorViewResponse = (new EditorView(
            $editorDispatcher,
            new LibraryItemAccessControl($editorDispatcher),
            $registry,
            new EditorDocumentFormatter(),
            $tasks
        ))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $document->getId())
        );

        self::assertInstanceOf(ViewResponse::class, $editorViewResponse);
        self::assertSame('/templates/app/editor.twig', $editorViewResponse->getTemplate());
        self::assertSame('/app/work-folders/' . (string) $project->getId(), $editorViewResponse->getData()['editor_work_folder_href']);

        $editorPayload = $editorViewResponse->getData()['document']->jsonSerialize();
        self::assertSame((string) $project->getId(), $editorPayload['work_folder']['id']);
        self::assertSame((string) $client->getId(), $editorPayload['work_folder']['parent_id']);
        self::assertSame((string) $task->getId(), $editorPayload['work_folder']['task_id']);

        $updateDispatcher = $this->createMock(\Shared\Infrastructure\CommandBus\Dispatcher::class);
        $updateDispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(\Ai\Application\Commands\ReadLibraryItemCommand::class))
            ->willReturn($document);

        $em = $this->editorEntityManager();
        $em->expects(self::once())->method('flush');

        $updateResponse = (new UpdateEditorDocumentRequestHandler(
            new LibraryItemAccessControl($updateDispatcher),
            $updateDispatcher,
            $this->validator(),
            $em,
            new EditorDocumentMergeService(),
            new EditorDocumentRevisionService($em),
            new EditorDocumentFormatter()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody([
                    'content' => 'Notes de travail ajoutées depuis le document de tâche.',
                    'editor_value' => [
                        ['type' => 'p', 'children' => [['text' => 'Notes de travail ajoutées depuis le document de tâche.']]],
                    ],
                    'editor_version' => 1,
                ])
        );

        $updatedPayload = json_decode((string) $updateResponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $updateResponse->getStatusCode());
        self::assertSame('Notes de travail ajoutées depuis le document de tâche.', $updatedPayload['content']);
        self::assertSame((string) $task->getId(), $updatedPayload['work_folder']['task_id']);
    }

    public function testCreateTaskInProjectCreatesEditorDocument(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);

        $createdDocument = null;
        $documents = $this->createMock(LibraryItemRepositoryInterface::class);
        $documents
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(function (DocumentEntity $document) use (&$createdDocument): bool {
                $createdDocument = $document;

                return $document->getTitle()->value === 'Prepare homepage copy'
                    && $document->getContent()->value === 'Draft the first version.'
                    && $document->getVisibility() === Visibility::WORKSPACE
                    && $document->getMeta('work_folder_name') === 'Website rebuild'
                    && is_string($document->getMeta('work_folder_task_id'))
                    && trim($document->getMeta('work_folder_task_id')) !== '';
            }))
            ->willReturnSelf();

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderTaskEntity $task): bool =>
                    $task->getFolder() === $folder
                    && $task->getTitle() === 'Prepare homepage copy'
                    && $task->getDescription() === 'Draft the first version.'
                    && $task->getDocument() instanceof DocumentEntity
            ))
            ->willReturnSelf();
        $tasks->expects(self::once())->method('flush');

        $response = (new CreateWorkFolderTaskRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $tasks,
            $documents,
            new EditorDocumentFormatter()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'title' => 'Prepare homepage copy',
                    'description' => 'Draft the first version.',
                    'priority' => 'high',
                    'due_at' => '2026-06-18',
                ])
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertInstanceOf(DocumentEntity::class, $createdDocument);
        self::assertStringContainsString('Prepare homepage copy', (string) $response->getBody());
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame((string) $createdDocument->getId(), $payload['document_id']);
        self::assertSame('/app/editor/' . (string) $createdDocument->getId(), $payload['document_href']);
    }

    public function testCreateTaskRejectsClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::never())->method('add');

        $documents = $this->createMock(LibraryItemRepositoryInterface::class);
        $documents->expects(self::never())->method('add');

        $this->expectException(ValidationException::class);

        (new CreateWorkFolderTaskRequestHandler(
            $this->validator(),
            $this->folderRepo($folder),
            $tasks,
            $documents,
            new EditorDocumentFormatter()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('folder_id', (string) $folder->getId())
                ->withParsedBody([
                    'title' => 'Should not exist',
                ])
        );
    }

    public function testUpdateTaskCompletesAndReopensTask(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks
            ->expects(self::exactly(2))
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($task->getId())))
            ->willReturn($task);
        $tasks->expects(self::exactly(2))->method('flush');

        $handler = new UpdateWorkFolderTaskRequestHandler($this->validator(2), $tasks);

        $done = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody(['status' => WorkFolderTaskStatus::DONE->value])
        );

        self::assertSame(200, $done->getStatusCode());
        self::assertNotNull($task->getCompletedAt());

        $open = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody(['status' => WorkFolderTaskStatus::TODO->value])
        );

        self::assertSame(200, $open->getStatusCode());
        self::assertNull($task->getCompletedAt());
    }

    public function testUpdateTaskMetadataSynchronizesDocumentTitle(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($task->getId())))
            ->willReturn($task);
        $tasks->expects(self::once())->method('flush');

        $response = (new UpdateWorkFolderTaskRequestHandler($this->validator(), $tasks))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody([
                    'title' => 'Validate homepage copy',
                    'description' => 'Review sections before sending.',
                    'status' => 'waiting',
                    'priority' => 'urgent',
                    'due_at' => '2026-06-18',
                    'remind_at' => '2026-06-17 14:30:00+00:00',
                ])
        );

        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Validate homepage copy', $payload['title']);
        self::assertSame('Validate homepage copy', $document->getTitle()->value);
        self::assertSame('Review sections before sending.', $payload['description']);
        self::assertSame('waiting', $payload['status']);
        self::assertSame('urgent', $payload['priority']);
        self::assertSame('2026-06-18', $task->getDueAt()?->format('Y-m-d'));
        self::assertSame('2026-06-17', $task->getRemindAt()?->format('Y-m-d'));
        self::assertSame('14:30', $task->getRemindAt()?->format('H:i'));
        self::assertNull($task->getCompletedAt());
    }

    public function testReadTaskReturnsDocumentLink(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($task->getId())))
            ->willReturn($task);

        $response = (new ReadWorkFolderTaskRequestHandler($tasks))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $task->getId())
        );
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame((string) $document->getId(), $payload['document_id']);
        self::assertSame('/app/editor/' . (string) $document->getId(), $payload['document_href']);
    }

    public function testDeleteTaskRemovesIt(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);
        $tasks->expects(self::once())->method('remove')->with($task)->willReturnSelf();
        $tasks->expects(self::once())->method('flush');

        $response = (new DeleteWorkFolderTaskRequestHandler($tasks))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $task->getId())
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"deleted":true', (string) $response->getBody());
    }

    public function testReadTaskRejectsCrossWorkspaceAccess(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($otherWorkspace, WorkFolderType::PROJECT, 'External project', $user);
        $document = Fixtures::document($otherWorkspace, $user, 'External task');
        $task = new WorkFolderTaskEntity($folder, 'External task', $document, $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);

        $this->expectException(NotFoundException::class);

        (new ReadWorkFolderTaskRequestHandler($tasks))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $task->getId())
        );
    }

    public function testAttachObjectToTask(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);
        $resource = Fixtures::document($workspace, $user, 'Brand brief');
        $resourceId = $resource->getId();

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($task->getId())))
            ->willReturn($task);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterByTask')->with($task)->willReturnSelf();
        $links->expects(self::once())->method('filterByResource')->with(WorkFolderLinkType::LIBRARY_ITEM, self::isInstanceOf(Id::class))->willReturnSelf();
        $links->expects(self::once())->method('count')->willReturn(0);
        $links
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderLinkEntity $link): bool =>
                    $link->getFolder() === $folder
                    && $link->getTask() === $task
                    && $link->getType() === WorkFolderLinkType::LIBRARY_ITEM
                    && $link->getResourceId()->equals($resourceId)
                    && $link->getTitle() === 'Brand brief'
                    && $link->getMetadata() === [
                        'resource_object' => 'document',
                        'resource_href' => '/app/editor/' . (string) $resourceId,
                    ]
            ))
            ->willReturnSelf();
        $links->expects(self::once())->method('flush');

        $response = (new CreateWorkFolderTaskLinkRequestHandler(
            $this->validator(),
            $tasks,
            $links,
            (new InMemoryLibraryItemRepository())->add($resource),
            $this->dataUnits(),
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody([
                    'type' => 'library_item',
                    'resource_id' => (string) $resourceId,
                    'title' => 'Brand brief',
                    'metadata' => [
                        'resource_object' => 'document',
                        'resource_href' => '/app/editor/' . (string) $resourceId,
                    ],
                ])
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('Brand brief', (string) $response->getBody());
        self::assertStringContainsString((string) $task->getId(), (string) $response->getBody());
        self::assertStringContainsString('resource_href', (string) $response->getBody());
    }

    public function testAttachLibraryObjectToTaskRejectsCrossWorkspaceResource(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);
        $externalResource = Fixtures::document($otherWorkspace, $user, 'External brief');

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::never())->method('filterByFolder');
        $links->expects(self::never())->method('add');

        $this->expectException(ValidationException::class);

        (new CreateWorkFolderTaskLinkRequestHandler(
            $this->validator(),
            $tasks,
            $links,
            (new InMemoryLibraryItemRepository())->add($externalResource),
            $this->dataUnits(),
            $this->assistants()
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody([
                    'type' => 'library_item',
                    'resource_id' => (string) $externalResource->getId(),
                    'title' => 'External brief',
                ])
        );
    }

    public function testListTaskLinksUsesTaskScope(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);
        $link = (new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, new Id(), $user))
            ->setTask($task)
            ->setTitle('Brand brief');

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterByTask')->with($task)->willReturnSelf();
        $links->expects(self::once())->method('setMaxResults')->willReturnSelf();
        $links->expects(self::once())->method('recentFirst')->willReturn(new ArrayIterator([$link]));

        $response = (new ListWorkFolderTaskLinksRequestHandler($tasks, $links, $this->linkResolver()))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withQueryParams(['limit' => '100'])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Brand brief', (string) $response->getBody());
        self::assertStringContainsString((string) $task->getId(), (string) $response->getBody());
    }

    public function testReorderTaskUpdatesSortOrder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);
        $tasks->expects(self::once())->method('flush');

        $response = (new ReorderWorkFolderTaskRequestHandler($this->validator(), $tasks))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $task->getId())
                ->withParsedBody(['sort_order' => 12])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(12, $task->getSortOrder());
        self::assertStringContainsString('"sort_order":12', (string) $response->getBody());
    }

    public function testDeleteRejectsFolderWithChildren(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $clientFolder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $children = $this->createMock(WorkFolderRepositoryInterface::class);
        $children->expects(self::once())->method('count')->willReturn(1);

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($clientFolder);
        $folders->method('filterByParent')->with($clientFolder)->willReturn($children);
        $folders->expects(self::never())->method('remove');

        $this->expectException(ValidationException::class);

        (new DeleteWorkFolderRequestHandler(
            $folders,
            new WorkFolderService($folders)
        ))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $clientFolder->getId())
        );
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }

    private function editorEntityManager(): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);

        $query = $this->getMockBuilder(Query::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOneOrNullResult'])
            ->getMock();
        $query->expects(self::once())->method('getOneOrNullResult')->willReturn(null);

        $qb = $this->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['where', 'setParameter', 'orderBy', 'setMaxResults', 'getQuery'])
            ->getMock();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('orderBy')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->expects(self::once())->method('getQuery')->willReturn($query);

        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createQueryBuilder'])
            ->getMock();
        $repository->expects(self::once())->method('createQueryBuilder')->willReturn($qb);

        $em
            ->expects(self::once())
            ->method('getRepository')
            ->willReturn($repository);
        $em->expects(self::once())->method('persist');

        return $em;
    }

    private function validator(int $times = 1): Validator
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::exactly($times))->method('validateRequest');

        return $validator;
    }

    private function linkResolver(): WorkFolderLinkResolver
    {
        $resolver = $this->createMock(WorkFolderLinkResolver::class);
        $resolver
            ->method('resolve')
            ->willReturnCallback(
                fn(WorkFolderLinkEntity $link): array => [
                    'is_available' => true,
                    'href' => '/app/editor/' . (string) $link->getResourceId(),
                    'title' => $link->getTitle(),
                    'object' => 'document',
                    'description' => 'Writer document',
                    'unavailable_reason' => null,
                ]
            );

        return $resolver;
    }

    private function dataUnits(): DataUnitRepositoryInterface
    {
        return $this->createMock(DataUnitRepositoryInterface::class);
    }

    private function assistants(): AssistantRepositoryInterface
    {
        return $this->createMock(AssistantRepositoryInterface::class);
    }

    private function folderRepo(WorkFolderEntity $folder): WorkFolderRepositoryInterface
    {
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->equals($folder->getId())))
            ->willReturn($folder);

        return $folders;
    }
}
