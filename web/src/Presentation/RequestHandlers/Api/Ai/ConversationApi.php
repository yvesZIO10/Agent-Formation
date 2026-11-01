<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\CreateConversationCommand;
use Ai\Domain\Entities\ConversationEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Presentation\Services\ChatFeatureGate;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Path(prefix: '/conversations')]
#[Route(path: '/', method: RequestMethod::POST)]
class ConversationApi extends AiServicesApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ?ChatFeatureGate $chat = null,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        // The chat view redirected when the feature was off, but the API
        // kept creating conversations.
        $this->chat?->assertEnabled($workspace);

        // Private mode, not the request, decides whether it is temporary.
        $command = new CreateConversationCommand($workspace, $user);

        /** @var ConversationEntity $conversation */
        $conversation = $this->dispatcher->dispatch($command);

        return new JsonResponse(
            new ConversationResource($conversation, ['messages']),
            headers: $conversation->isTemporary()
                ? ['Cache-Control' => 'no-store, private']
                : []
        );
    }
}
