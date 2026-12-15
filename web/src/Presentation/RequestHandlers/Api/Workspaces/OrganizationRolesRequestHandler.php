<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\OrganizationRoles;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Organization business roles API (`@DAF`, `@Comptable`, `@IT`…) & directory for `@` mentions and SOP sharing:
 * - GET    /[uuid:id]/roles           (any workspace member: lists roles + teams + members for @ autocomplete & sharing)
 * - POST   /[uuid:id]/roles           (creator/admin/owner: creates a business role inline or from Organization UI)
 * - PATCH  /[uuid:id]/roles/[uuid:rid] (admin/owner: updates role name, color, description, and assigned members)
 * - DELETE /[uuid:id]/roles/[uuid:rid] (admin/owner: deletes a role)
 */
#[Route(path: '/[uuid:id]/roles', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/roles', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/roles/[uuid:rid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/roles/[uuid:rid]', method: RequestMethod::DELETE)]
class OrganizationRolesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private OrganizationRoles $roles,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');

        $permission = match ($method) {
            RequestMethod::GET->value => Permission::TEAM_READ,
            default => Permission::WORKSPACE_MANAGE,
        };

        $workspace = $this->ac->getGrantedWorkspace($permission, $user, $wsId);
        $canManage = $this->ac->canManageWorkspace($user, $workspace);
        $body = json_decode(json_encode($request->getParsedBody() ?? []), true);
        if (!is_array($body)) {
            $body = [];
        }
        $rid = (string) ($request->getAttribute('rid') ?? '');

        try {
            if ($method === RequestMethod::GET->value) {
                return new JsonResponse(['data' => $this->roles->directory($workspace, $canManage)]);
            }

            if ($method === RequestMethod::POST->value) {
                return new JsonResponse(['data' => $this->roles->create($workspace, $body)], StatusCode::CREATED);
            }

            if ($method === RequestMethod::PATCH->value) {
                return new JsonResponse(['data' => $this->roles->update($workspace, $rid, $body)]);
            }

            if ($method === RequestMethod::DELETE->value) {
                $this->roles->delete($workspace, $rid);

                return new JsonResponse(['data' => ['deleted' => true]]);
            }

            throw new HttpException(statusCode: StatusCode::METHOD_NOT_ALLOWED);
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
