<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\AuditJournal;
use User\Domain\Entities\UserEntity;

/**
 * When the support of the platform opened this company, and why (lot 6, palier 7, PR 6): read back from the signed
 * ledger, for who manages the company. Signed « the platform »: the name of the super-admin is not given.
 */
#[Route(path: '/[uuid:id]/support-visits', method: RequestMethod::GET)]
class SupportVisitsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private WorkspaceAccessControl $ac, private AuditJournal $journal)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        return new JsonResponse(['data' => $this->journal->supportVisits((string) $workspace->getId())], headers: ['Cache-Control' => 'no-store']);
    }
}
