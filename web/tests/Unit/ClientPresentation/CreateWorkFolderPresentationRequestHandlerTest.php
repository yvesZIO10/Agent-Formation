<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ArrayIterator;
use ClientPresentation\Application\Services\ClientPresentationTemplateCatalog;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\ClientPresentations\ApplyClientPresentationTemplateRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Presentations\CreateWorkFolderPresentationRequestHandler;
use Presentation\Validation\Validator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class CreateWorkFolderPresentationRequestHandlerTest extends TestCase
{
    public function testCreatesPresentationFromEditableWorkFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user);
        $folders = (new InMemoryWorkFolderRepository())->add($folder);
        $presentations = new RecordingClientPresentationRepository();

        $request = (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('folder_id', (string) $folder->getId());

        $response = (new CreateWorkFolderPresentationRequestHandler(
            $folders,
            $presentations,
            $this->createMock(ClientPresentationCommentRepositoryInterface::class),
            $this->createMock(ClientPresentationRecipientRepositoryInterface::class)
        ))->handle($request);

        self::assertSame(201, $response->getStatusCode());
        self::assertCount(1, $presentations->added);
        self::assertSame('Presentation - ADS', $presentations->added[0]->getTitle());
    }

    public function testApplyingTemplateAppendsBlocksWithoutDeletingExistingContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user);
        $existingBlock = [
            'id' => 'existing-intro',
            'type' => 'paragraph',
            'data' => ['text' => 'Contenu client deja prepare.'],
        ];
        $presentation = new ClientPresentationEntity(
            $workspace,
            $user,
            $folder,
            'Presentation - ADS',
            [
                'time' => 1,
                'blocks' => [$existingBlock],
                'version' => '2.0.0',
            ]
        );
        $presentations = (new RecordingClientPresentationRepository())->add($presentation);

        $validator = $this->createMock(Validator::class);
        $validator
            ->expects(self::once())
            ->method('validateRequest');

        $comments = $this->createMock(ClientPresentationCommentRepositoryInterface::class);
        $comments->method('filterByPresentation')->willReturnSelf();
        $comments->method('sortByCreated')->willReturnSelf();
        $comments->method('getIterator')->willReturn(new ArrayIterator([]));

        $recipients = $this->createMock(ClientPresentationRecipientRepositoryInterface::class);
        $recipients->method('filterByPresentation')->willReturnSelf();
        $recipients->method('getIterator')->willReturn(new ArrayIterator([]));

        $request = (new ServerRequest())
            ->withParsedBody(['template' => 'asset_gallery'])
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $presentation->getId());

        $response = (new ApplyClientPresentationTemplateRequestHandler(
            $validator,
            new ClientPresentationTemplateCatalog(),
            $presentations,
            $comments,
            $recipients
        ))->handle($request);

        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $blocks = $payload['content']['blocks'] ?? [];

        self::assertSame(200, $response->getStatusCode());
        self::assertGreaterThan(1, count($blocks));
        self::assertSame($existingBlock, $blocks[0]);
        self::assertSame($existingBlock, $presentation->getContent()['blocks'][0]);
    }
}

final class RecordingClientPresentationRepository implements ClientPresentationRepositoryInterface
{
    /** @var ClientPresentationEntity[] */
    public array $added = [];

    /** @var ClientPresentationEntity[] */
    private array $items = [];

    public function add(ClientPresentationEntity $presentation): static
    {
        $this->added[] = $presentation;
        $this->items[] = $presentation;
        return $this;
    }

    public function remove(ClientPresentationEntity $presentation): static
    {
        return $this;
    }

    public function ofId(Id $id): ClientPresentationEntity
    {
        foreach ($this->items as $item) {
            if ($item->getId()->equals($id)) {
                return $item;
            }
        }

        throw new ClientPresentationNotFoundException($id);
    }

    public function ofPublicToken(string $token): ClientPresentationEntity
    {
        throw new ClientPresentationNotFoundException($token);
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this;
    }

    public function filterByUser(UserEntity $user): static
    {
        return $this;
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this;
    }

    public function filterByStatus(string $status): static
    {
        return $this;
    }

    public function sortByUpdated(SortDirection $dir): static
    {
        return $this;
    }

    public function sortByCreated(SortDirection $dir): static
    {
        return $this;
    }

    public function getIterator(): \Iterator
    {
        return new ArrayIterator([]);
    }

    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }

    public function count(): int
    {
        return 0;
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}
