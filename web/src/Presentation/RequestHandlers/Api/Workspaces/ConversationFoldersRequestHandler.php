<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Domain\Entities\ConversationFolderEntity;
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

/** The folders of the signed-in creator, by name, and a new one. */
#[Route(path: '/[uuid:id]/conversation-folders', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/conversation-folders', method: RequestMethod::POST)]
class ConversationFoldersRequestHandler extends ConversationApi implements RequestHandlerInterface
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
            $folders = $this->em->getRepository(ConversationFolderEntity::class)
                ->findBy(['workspace' => $workspace, 'owner' => $user], ['pinnedAt' => 'DESC', 'name' => 'ASC'], 200);

            return new JsonResponse(['data' => array_map(ConversationResource::folder(...), $folders)]);
        }

        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
            'instructions' => 'nullable|string|max:8000',
        ]);
        $body = $request->getParsedBody();
        $folder = new ConversationFolderEntity($workspace, $user, (string) $body->name);
        if (isset($body->description)) {
            $folder->describe((string) $body->description);
        }
        if (isset($body->instructions)) {
            $folder->instruct((string) $body->instructions);
        }
        $this->em->persist($folder);

        return new JsonResponse(ConversationResource::folder($folder), StatusCode::CREATED);
    }
}
