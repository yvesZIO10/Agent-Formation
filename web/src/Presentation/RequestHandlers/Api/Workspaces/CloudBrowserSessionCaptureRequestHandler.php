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
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Lot 12, PR 12.1: Exports the authenticated browser `storageState`, encrypts it with
 * WrappedDek (30-day TTL), closes the live Chromium tab, and returns the saved session.
 */
#[Route(path: '/[uuid:id]/cloud-sessions/[uuid:csid]/capture', method: RequestMethod::POST)]
class CloudBrowserSessionCaptureRequestHandler extends WorkspaceApi implements RequestHandlerInterface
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
        if ($creator === null || !$creator->getId()->equals($user->getId())) {
            throw new HttpException(
                message: 'Seul le créateur ayant ouvert cette session de connexion peut la capturer.',
                statusCode: StatusCode::FORBIDDEN,
            );
        }

        try {
            $saved = $this->sessions->captureAndEncrypt($session, $user);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::CONFLICT,
                errorCode: 'cloud_session_capture_failed',
                previous: $e,
            );
        }

        return new JsonResponse(['data' => CloudBrowserSessions::view($saved)]);
    }
}
