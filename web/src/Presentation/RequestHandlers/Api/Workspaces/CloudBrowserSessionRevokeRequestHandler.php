<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CloudBrowserSessions;
use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Lot 12, PR 12.1: 1-click revocation of a Cloud Capture browser session:
 * wipes encrypted state & wrapped DEK and closes any live Chromium session.
 */
#[Route(path: '/[uuid:id]/cloud-sessions/[uuid:csid]', method: RequestMethod::DELETE)]
class CloudBrowserSessionRevokeRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private CloudBrowserSessions $sessions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id'),
        );

        $session = $this->em->find(CloudBrowserSessionEntity::class, new Id($request->getAttribute('csid')));
        if (!$session instanceof CloudBrowserSessionEntity || !$session->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'csid');
        }
        $creator = $session->getCreatedBy();
        if ($creator !== null && !$creator->getId()->equals($user->getId()) && !$this->ac->canManageWorkspace($user, $workspace)) {
            throw new HttpException(
                message: 'Seul son créateur ou un administrateur peut révoquer cette session cloud.',
                statusCode: StatusCode::FORBIDDEN,
            );
        }

        $revoked = $this->sessions->revoke($session, $user);

        return new JsonResponse(['data' => CloudBrowserSessions::view($revoked)]);
    }
}
