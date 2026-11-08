<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The threads of the signed-in creator, the latest first, and a new one. */
#[Route(path: '/[uuid:id]/conversations', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/conversations', method: RequestMethod::POST)]
class ConversationsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $user = $this->user($request);

        if ($request->getMethod() === RequestMethod::GET->value) {
            $threads = $this->em->getRepository(ConversationEntity::class)
                ->findBy(['workspace' => $workspace, 'owner' => $user], ['pinnedAt' => 'DESC', 'updatedAt' => 'DESC'], 100);

            return new JsonResponse(['data' => array_map(
                static fn(ConversationEntity $c): array => ConversationResource::summary($c),
                $threads,
            )]);
        }

        $this->validator->validateRequest($request, ['title' => 'nullable|string|max:200']);
        $conversation = new ConversationEntity($workspace, $user, (string) ($request->getParsedBody()->title ?? ''));
        $this->em->persist($conversation);

        return new JsonResponse(ConversationResource::summary($conversation), StatusCode::CREATED);
    }
}
