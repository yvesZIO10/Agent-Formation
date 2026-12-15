<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\DemoBrowserClient;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Lot 12, PR 12.1: Proxies the current JPEG viewport snapshot of an active live
 * Cloud Capture browser session, strictly scoped by workspace.
 */
#[Route(path: '/[uuid:id]/cloud-sessions/[uuid:csid]/frame', method: RequestMethod::GET)]
class CloudBrowserSessionFrameRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private DemoBrowserClient $browser,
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
        if ($creator === null || !$creator->getId()->equals($user->getId())) {
            throw new HttpException(
                message: 'Seul le créateur ayant ouvert cette session de connexion peut consulter son écran en direct.',
                statusCode: StatusCode::FORBIDDEN,
            );
        }

        $liveId = $session->getLiveBrowserSessionId();
        $token = $session->getLiveStreamToken();
        if ($liveId === null || $token === null) {
            throw new NotFoundException(param: 'csid');
        }

        try {
            $jpeg = $this->browser->fetchFrame($liveId, $token);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'cloud_browser_frame_unavailable',
                previous: $e,
            );
        }

        $response = (new Response())
            ->withHeader('Content-Type', 'image/jpeg')
            ->withHeader('Cache-Control', 'no-store');
        $response->getBody()->write($jpeg);

        return $response;
    }
}
