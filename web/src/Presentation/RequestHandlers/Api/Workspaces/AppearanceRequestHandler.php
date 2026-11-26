<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\Captions;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * The appearance of the company's space (lot 6, palier 7, PR 5), set by who manages it: its colour, for every member
 * and in both themes, and the word that welcomes them on their home. Its logo is set with the logo of its guides.
 * Since 23/11, the style its videos' subtitles start with (Captions): a video retouched keeps its own.
 */
#[Route(path: '/[uuid:id]/appearance', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/webinar-defaults', method: RequestMethod::PUT)]
class AppearanceRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];

        if (str_ends_with($request->getUri()->getPath(), '/webinar-defaults')) {
            try {
                $workspace->setWebinarDefaults($body);
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar_defaults');
            }
            $this->em->flush();
            $this->audit->recordBestEffort('workspace.webinar_defaults.updated', 'success', 'user', (string) $user->getId(), 'workspace', (string) $workspace->getId(), (string) $workspace->getId());

            return new JsonResponse(['data' => $workspace->getWebinarDefaults()], headers: ['Cache-Control' => 'no-store']);
        }

        $now = $workspace->getAppearance();

        try {
            $workspace->setAppearance(
                array_key_exists('accent', $body) ? $body['accent'] : $now['accent'],
                array_key_exists('welcome', $body) ? $body['welcome'] : $now['welcome'],
            );
            if (array_key_exists('captions', $body)) {
                $workspace->setCaptions(Captions::read($body['captions']) + $workspace->getCaptions());
            }
            if (array_key_exists('webinar_defaults', $body) && is_array($body['webinar_defaults'])) {
                $workspace->setWebinarDefaults($body['webinar_defaults']);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_appearance');
        }
        $this->em->flush();
        $this->audit->recordBestEffort('workspace.appearance.updated', 'success', 'user', (string) $user->getId(), 'workspace', (string) $workspace->getId(), (string) $workspace->getId());

        return new JsonResponse(['data' => $workspace->getAppearance() + ['captions' => $workspace->getCaptions() + Captions::DEFAULT, 'webinar_defaults' => $workspace->getWebinarDefaults()]]);
    }
}
