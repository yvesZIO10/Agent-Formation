<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Visibility;
use ArrayIterator;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use ClientPresentation\Application\Services\ClientPresentationAssetProvider;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderContactRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderLinkResolver;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class ClientPresentationAssetProviderTest extends TestCase
{
    public function testPrivateTaskDocumentIsNotExposedAsPresentationAsset(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $owner);
        $document = Fixtures::document($workspace, $owner, 'PRIVATE-PRESENTATION-TITLE');
        $document->setVisibility(Visibility::PRIVATE);
        $document->setContent(new Content('PRIVATE-PRESENTATION-CONTENT'));
        $task = (new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner))
            ->setDescription('Visible task description.');

        $asset = $this->provider(task: $task)->assetsForFolder($folder)[0];
        $serialized = json_encode($asset, JSON_THROW_ON_ERROR);

        self::assertSame('task', $asset['type']);
        self::assertNull($asset['preview_url']);
        self::assertNull($asset['metadata']['document_id']);
        self::assertNull($asset['metadata']['document_title']);
        self::assertStringNotContainsString('PRIVATE-PRESENTATION-TITLE', $serialized);
        self::assertStringNotContainsString('PRIVATE-PRESENTATION-CONTENT', $serialized);
    }

    public function testWorkspaceTaskDocumentKeepsPresentationPreview(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $owner);
        $document = Fixtures::document($workspace, $owner, 'Shared task document');
        $document->setVisibility(Visibility::WORKSPACE);
        $task = new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner);

        $asset = $this->provider(task: $task)->assetsForFolder($folder, $owner)[0];

        self::assertSame('/app/editor/' . (string) $document->getId(), $asset['preview_url']);
        self::assertSame((string) $document->getId(), $asset['metadata']['document_id']);
        self::assertSame('Shared task document', $asset['metadata']['document_title']);

        $document->setVisibility(Visibility::PUBLIC);
        $publicAsset = $this->provider(task: $task)->assetsForFolder($folder, $owner)[0];
        self::assertSame('/app/editor/' . (string) $document->getId(), $publicAsset['preview_url']);
    }

    public function testPrivateLinkedLibraryItemIsAvailableToItsAuthorizedViewer(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brand launch', $owner);
        $image = Fixtures::image($workspace, $owner, 'Private moodboard');
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $image->getId(),
            $owner,
        );
        $provider = $this->provider(link: $link, libraryItem: $image);

        self::assertSame([], $provider->assetsForFolder($folder));

        $assets = $provider->assetsForFolder($folder, $owner);
        self::assertCount(1, $assets);
        self::assertSame('image', $assets[0]['type']);
        self::assertSame('attachment', $assets[0]['presentation_mode']);
        self::assertSame('Private moodboard', $assets[0]['title']);
    }

    public function testEveryMemoryItemIsExposedAsNativeTextWithoutTruncation(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brand launch', $owner);
        $body = str_repeat('Contenu de présentation. ', 400);
        $item = (new WorkFolderItemEntity(
            $folder,
            WorkFolderItemType::ARTIFACT,
            'Synthèse stratégique',
            $owner,
        ))->setBody($body);

        $asset = $this->provider(item: $item)->assetsForFolder($folder, $owner)[0];

        self::assertSame('native_text', $asset['presentation_mode']);
        self::assertSame(trim($body), $asset['metadata']['text']);
        self::assertGreaterThan(6000, strlen($asset['metadata']['text']));
    }

    public function testLinkedConversationBecomesNativePresentationText(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Agence X', $owner);
        $conversation = Fixtures::conversation($workspace, $owner);
        Fixtures::userMessage($conversation, $owner, 'Préparer la recommandation créative.');
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::CONVERSATION,
            $conversation->getId(),
            $owner,
        );

        $asset = $this->provider(link: $link, libraryItem: $conversation)
            ->assetsForFolder($folder, $owner)[0];

        self::assertSame('conversation', $asset['type']);
        self::assertSame('native_text', $asset['presentation_mode']);
        self::assertStringContainsString('Préparer la recommandation créative.', $asset['metadata']['text']);
    }

    public function testLinkedVisualStudioCanvasIsAvailableAsAttachment(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brand launch', $owner);
        $project = new VisualStudioProjectEntity($workspace, $owner, 'Moodboard canvas', [
            'nodes' => [['id' => 'node-a'], ['id' => 'node-b']],
            'edges' => [['id' => 'edge-a']],
        ]);
        $project->setMetadata(['work_folder_id' => (string) $folder->getId()]);

        $projects = $this->createMock(VisualStudioProjectRepositoryInterface::class);
        $projects->method('filterByWorkspace')->willReturnSelf();
        $projects->method('filterByUser')->willReturnSelf();
        $projects->method('filterByStatus')->willReturnSelf();
        $projects->method('sortByUpdated')->willReturnSelf();
        $projects->method('getIterator')->willReturn(new ArrayIterator([$project]));

        $asset = $this->provider(visualStudioProjects: $projects)
            ->assetsForFolder($folder, $owner)[0];

        self::assertSame('visual_studio', $asset['type']);
        self::assertSame('attachment', $asset['presentation_mode']);
        self::assertSame(2, $asset['metadata']['nodes_count']);
        self::assertSame(1, $asset['metadata']['edges_count']);
    }

    private function provider(
        ?WorkFolderTaskEntity $task = null,
        ?WorkFolderItemEntity $item = null,
        ?WorkFolderLinkEntity $link = null,
        ?AbstractLibraryItemEntity $libraryItem = null,
        ?VisualStudioProjectRepositoryInterface $visualStudioProjects = null,
    ): ClientPresentationAssetProvider {
        $libraryItems = new InMemoryLibraryItemRepository();
        if ($libraryItem !== null) {
            $libraryItems->add($libraryItem);
        }

        $tasks = new InMemoryWorkFolderTaskRepository();
        if ($task !== null) {
            $tasks->add($task);
        }

        $items = new InMemoryWorkFolderItemRepository();
        if ($item !== null) {
            $items->add($item);
        }

        $links = new InMemoryWorkFolderLinkRepository();
        if ($link !== null) {
            $links->add($link);
        }

        $dataUnits = $this->createStub(DataUnitRepositoryInterface::class);

        return new ClientPresentationAssetProvider(
            $items,
            $links,
            $tasks,
            new InMemoryWorkFolderContactRepository(),
            $libraryItems,
            new WorkFolderLinkResolver(
                $libraryItems,
                $dataUnits,
                $this->createStub(AssistantRepositoryInterface::class)
            ),
            $dataUnits,
            $visualStudioProjects,
        );
    }
}
