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
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Lot 12, PR 12.1: Forwards a human login gesture (click, type, press_key, scroll, navigate)
 * to an active live Cloud Capture browser session.
 */
#[Route(path: '/[uuid:id]/cloud-sessions/[uuid:csid]/action', method: RequestMethod::POST)]
class CloudBrowserSessionActionRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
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
                message: 'Seul le créateur ayant ouvert cette session de connexion peut interagir avec elle.',
                statusCode: StatusCode::FORBIDDEN,
            );
        }

        $this->validator->validateRequest($request, [
            'action' => 'required|string|in:click,dblclick,type,press_key,scroll,navigate,observe,back,forward,reload',
            'x' => 'nullable|numeric',
            'y' => 'nullable|numeric',
            'text' => 'nullable|string|max:500',
            'key' => 'nullable|string|max:40',
            'url' => 'nullable|string|max:2048',
            'delta_x' => 'nullable|numeric',
            'delta_y' => 'nullable|numeric',
            'human' => 'nullable|boolean',
        ]);

        $body = json_decode(json_encode($request->getParsedBody(), JSON_THROW_ON_ERROR), true);
        $payload = is_array($body) ? $body : [];

        try {
            $result = $this->sessions->interact($session, $payload);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::BAD_GATEWAY,
                errorCode: 'cloud_browser_action_failed',
                previous: $e,
            );
        }

        return new JsonResponse(['data' => $result]);
    }
}
