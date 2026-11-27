<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\WorkspaceKnowledge;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/** Create, rename/move, or delete folders in the company's Knowledge Base. */
#[Route(path: '/[uuid:id]/knowledge/folders', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/folders/[uuid:fid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/knowledge/folders/[uuid:fid]', method: RequestMethod::DELETE)]
class KnowledgeFoldersRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $user = $this->user($request);
        $method = $request->getMethod();
        $fid = $request->getAttribute('fid');

        try {
            if ($method === RequestMethod::POST->value) {
                $body = (array) ($request->getParsedBody() ?? []);
                $folder = $this->knowledge->createFolder(
                    $workspace,
                    $user,
                    (string) ($body['name'] ?? ''),
                    is_string($body['parent_id'] ?? null) ? $body['parent_id'] : null,
                    is_string($body['description'] ?? null) ? $body['description'] : null,
                );

                return new JsonResponse(['data' => $folder], StatusCode::CREATED);
            }

            if ($method === RequestMethod::PATCH->value) {
                $body = (array) ($request->getParsedBody() ?? []);
                $folder = $this->knowledge->updateFolder($workspace, (string) $fid, $body);

                return new JsonResponse(['data' => $folder]);
            }

            $this->knowledge->deleteFolder($workspace, (string) $fid);

            return new EmptyResponse();
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
