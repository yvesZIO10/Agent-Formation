<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ClassificationEntity;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\SpeakerNames;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMetadataPolicy;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\CommunitySharingNotSupportedException;
use Ai\Domain\Exceptions\TemporaryItemSharingException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Container\Attributes\Inject;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\ClassificationResource;
use Presentation\Resources\Api\ArtifactResource;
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
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateItemRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LegacyContentMigrator $legacyContentMigrator,
        private ProviderMetadataPolicy $providerMetadataPolicy,
        #[Inject('config.security.provider_metadata_writes_enabled')]
        private bool $providerMetadataWritesEnabled = false,
        private ?LoggerInterface $logger = null,
        #[Inject('option.features.community.is_enabled')]
        private bool $communityEnabled = false,
        private ?\AgentWork\Application\DeliverableEdits $deliverableEdits = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        $payload = (object) $request->getParsedBody();

        $cmd = new UpdateLibraryItemCommand(
            $request->getAttribute('id'),
        );

        if (property_exists($payload, 'title')) {
            $cmd->setTitle($payload->title);
        }

        if (property_exists($payload, 'content')) {
            $cmd->setContent($payload->content);
        }

        if (property_exists($payload, 'visibility')) {
            $cmd->setVisibility($payload->visibility);
        }

        $sharing = (property_exists($payload, 'visibility') && (int) $payload->visibility > 0)
            || (property_exists($payload, 'community') && $payload->community);
        if ($sharing && $this->keptByAuthor($request->getAttribute('id'))) {
            throw new HttpException(
                __('This conversation holds passages from internal documents checked against your own access: it cannot be shared.'),
                StatusCode::UNPROCESSABLE_ENTITY,
                'visibility',
                errorCode: 'workspace_knowledge_not_shareable',
            );
        }

        if (property_exists($payload, 'community')) {
            $cmd->community = (bool) $payload->community;

            // Withdrawing is always allowed; publishing needs the feature on
            // and an item the feed can show (it lists images and videos).
            if ($cmd->community) {
                $this->denyUnlessCommunityShareable($request->getAttribute('id'));
            }
        }

        if (property_exists($payload, 'meta')) {
            foreach ($payload->meta as $key => $value) {
                if ($key === 'speakers' || $key === 'speaker_members') {
                    $cmd->addMeta($key, (new SpeakerNames($value))->names);
                    continue;
                }

                if (!is_string($key) || !is_string($value)) {
                    continue;
                }

                if ($this->providerMetadataPolicy->isReserved($key)) {
                    $this->logger?->warning('Reserved library metadata write rejected', [
                        'reason' => 'provider_metadata',
                        'key_digest' => hash(
                            'sha256',
                            strtolower(trim($key)),
                        ),
                        'item_digest' => hash(
                            'sha256',
                            (string) $request->getAttribute('id'),
                        ),
                    ]);

                    throw new HttpException(
                        $this->providerMetadataWritesEnabled
                            ? 'Provider metadata is read-only.'
                            : 'Provider metadata writes are temporarily disabled.',
                        $this->providerMetadataWritesEnabled
                            ? StatusCode::FORBIDDEN
                            : StatusCode::SERVICE_UNAVAILABLE,
                        'meta.' . $key,
                        errorCode: 'reserved_provider_metadata',
                    );
                }

                $cmd->addMeta($key, $value);
            }
        }

        if (property_exists($payload, 'is_pinned')) {
            $cmd->setPinned((bool) $payload->is_pinned);
        }

        if (
            property_exists($payload, 'temporary')
            && $payload->temporary === false
        ) {
            $cmd->requestPermanent();
        }

        if (property_exists($payload, 'read')) {
            $cmd->read = (bool) $payload->read;
        }

        try {
            /** @var AbstractLibraryItemEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (CommunitySharingNotSupportedException $th) {
            throw new ValidationException(
                'This item cannot be shared with the community.',
                'community',
                previous: $th
            );
        } catch (TemporaryItemSharingException $th) {
            throw new ValidationException(
                'Temporary items cannot be shared. Save the item first.',
                'visibility',
                previous: $th
            );
        }

        if ($item instanceof ConversationEntity) {
            $this->legacyContentMigrator->migrateConversation($item);
        }

        // An Agent's deliverable edited in the chat's Canvas (measure, 26/09).
        if ($item instanceof ArtifactEntity && property_exists($payload, 'content')) {
            $this->deliverableEdits?->record($item);
        }

        match (true) {
            $item instanceof TranscriptionEntity => $resource = new TranscriptionResource($item),
            $item instanceof SpeechEntity => $resource = new SpeechResource($item),
            $item instanceof ImageEntity => $resource = new ImageResource($item),
            $item instanceof VideoEntity => $resource = new VideoResource($item),
            $item instanceof ConversationEntity => $resource = new ConversationResource($item),
            $item instanceof IsolatedVoiceEntity => $resource = new IsolatedVoiceResource($item),
            $item instanceof ClassificationEntity => $resource = new ClassificationResource($item),
            $item instanceof MemoryEntity => $resource = new MemoryResource($item),
            $item instanceof ArtifactEntity => $resource = new ArtifactResource($item),
            $item instanceof CompositionEntity => $resource = new CompositionResource($item),
            $item instanceof DocumentEntity => $resource = new DocumentResource($item),
            default => throw new NotFoundException(param: 'id'),
        };

        return new JsonResponse($resource);
    }

    private function keptByAuthor(string $id): bool
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        return \Ai\Domain\Services\LibraryItemReadPolicy::keptByAuthor($item);
    }

    private function denyUnlessCommunityShareable(string $id): void
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (
            !$this->communityEnabled
            || !($item instanceof ImageEntity || $item instanceof VideoEntity)
        ) {
            throw new HttpException(
                'Community sharing is not available for this item.',
                StatusCode::FORBIDDEN,
                'community',
                errorCode: 'community_unavailable',
            );
        }
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'title' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|string',
            // 2 is PUBLIC, which community sharing sets alongside the listing.
            'visibility' => 'integer|in:0,1,2',
            // Only image and video items accept this; the handler refuses the
            // rest, since the feed lists nothing else.
            'community' => 'sometimes|boolean',
            'meta' => 'sometimes|array',
            'temporary' => 'sometimes|boolean',
            'is_pinned' => 'sometimes|boolean',
            'read' => 'sometimes|boolean'
        ]);

        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $parsedBody = $req->getParsedBody();
        $has = static fn(string $key): bool => is_array($parsedBody)
            ? array_key_exists($key, $parsedBody)
            : (is_object($parsedBody) && property_exists($parsedBody, $key));

        // Publishing to the community feed widens the audience just like a
        // visibility change, so it needs the same owner-level right.
        $permission = $has('visibility') || $has('community')
            ? Permission::LIBRARY_ITEM_DELETE
            : Permission::LIBRARY_ITEM_EDIT;

        $this->ac->denyUnlessGranted(
            $permission,
            $user,
            $req->getAttribute("id")
        );
    }
}
