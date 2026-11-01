<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Domain\ValueObjects\ModelContext;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\Exceptions\InvalidValueException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a connector interface wants the model to know on the member's next
 * turns (ui/update-model-context). Each update replaces the last.
 */
#[Route(path: '/views/[uuid:id]/context', method: RequestMethod::PUT)]
class UpdateViewContextRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $view = $this->ac->view($request->getAttribute('id'), $ws, $user);
        $payload = ViewPayload::of($request);

        try {
            $view->setModelContext(new ModelContext([
                'content' => $payload['content'] ?? null,
                'structuredContent' => $payload['structuredContent'] ?? null,
            ]));
        } catch (InvalidValueException $th) {
            throw new HttpException('The interface sent a context that is not valid.', previous: $th);
        }

        return new EmptyResponse();
    }
}
