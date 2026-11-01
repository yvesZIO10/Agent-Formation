<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ClassificationEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Ai\Infrastructure\Services\Luma\QueueItemSynchronizer as LumaQueueItemSynchronizer;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ArtifactResource;
use Presentation\Resources\Api\ClassificationResource;
use Presentation\Resources\Api\CompositionResource;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Resources\Api\DocumentResource;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\IsolatedVoiceResource;
use Presentation\Resources\Api\MemoryResource;
use Presentation\Resources\Api\SpeechResource;
use Presentation\Resources\Api\TranscriptionResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadItemRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $ac,
        private Dispatcher $dispatcher,
        private QueueItemSynchronizer $falAiSyncer,
        private LumaQueueItemSynchronizer $lumaSyncer,
        private LegacyContentMigrator $legacyContentMigrator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cmd = new ReadLibraryItemCommand(
            $request->getAttribute('id'),
        );

        try {
            /** @var AbstractLibraryItemEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        /** @var \User\Domain\Entities\UserEntity $user */
        $user = $request->getAttribute(\User\Domain\Entities\UserEntity::class);
        try {
            $this->ac->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $item
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        $item = $this->falAiSyncer->sync($item);
        $item = $this->lumaSyncer->sync($item);

        if ($item instanceof ConversationEntity) {
            $this->legacyContentMigrator->migrateConversation($item);
        }

        match (true) {
            $item instanceof TranscriptionEntity => $resource = new TranscriptionResource($item),
            $item instanceof SpeechEntity => $resource = new SpeechResource($item),
            $item instanceof ImageEntity => $resource = new ImageResource($item),
            $item instanceof VideoEntity => $resource = new VideoResource($item),
            $item instanceof ConversationEntity => $resource = new ConversationResource($item, ['messages']),
            $item instanceof IsolatedVoiceEntity => $resource = new IsolatedVoiceResource($item),
            $item instanceof ClassificationEntity => $resource = new ClassificationResource($item),
            $item instanceof CompositionEntity => $resource = new CompositionResource($item),
            $item instanceof ArtifactEntity => $resource = new ArtifactResource($item),
            $item instanceof MemoryEntity => $resource = new MemoryResource($item),
            $item instanceof DocumentEntity => $resource = new DocumentResource($item),
            default => throw new NotFoundException(param: 'id'),
        };

        return new JsonResponse(
            $resource,
            headers: $item instanceof ConversationEntity && $item->isTemporary()
                ? ['Cache-Control' => 'no-store, private']
                : []
        );
    }
}
