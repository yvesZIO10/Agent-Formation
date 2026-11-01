<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/sites/[uuid:site_id]', method: RequestMethod::DELETE)]
final class DisconnectSharePointSiteRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointConnectionService $service,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'confirmation' => 'required|string|in:DISCONNECT',
        ]);
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $site = $this->sites->findForWorkspaceAndId(
            $workspace->getId(),
            new Id((string) $request->getAttribute('site_id')),
        );
        if ($site === null) {
            throw new NotFoundException();
        }
        $this->service->disconnectSite($operator, $site);

        return new JsonResponse(['state' => $site->getState()->value], headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
