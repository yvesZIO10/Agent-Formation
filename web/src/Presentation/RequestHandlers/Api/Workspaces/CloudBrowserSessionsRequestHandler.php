<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CloudBrowserSessions;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 12, PR 12.1: List and create encrypted Cloud Capture Web browser sessions.
 */
#[Route(path: '/[uuid:id]/cloud-sessions', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/cloud-sessions', method: RequestMethod::POST)]
class CloudBrowserSessionsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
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

        if ($request->getMethod() === RequestMethod::GET->value) {
            $list = $this->sessions->listForWorkspace($workspace);

            return new JsonResponse([
                'data' => array_map([CloudBrowserSessions::class, 'view'], $list),
                'quota' => $this->sessions->quotaForWorkspace($workspace),
            ]);
        }

        $this->validator->validateRequest($request, [
            'target_url' => 'required|string|max:2048',
            'label' => 'nullable|string|max:120',
        ]);

        /** @var object{target_url:string,label?:?string} */
        $payload = $request->getParsedBody();

        try {
            $started = $this->sessions->startLiveLogin(
                $workspace,
                $user,
                $payload->target_url,
                $payload->label ?? null,
            );
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_url',
                previous: $e,
            );
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::BAD_GATEWAY,
                errorCode: 'cloud_browser_unavailable',
                previous: $e,
            );
        }

        return new JsonResponse([
            'data' => CloudBrowserSessions::view($started['session']),
            'live' => [
                'url' => $started['live']['url'] ?? $started['session']->getTargetUrl(),
                'title' => $started['live']['title'] ?? '',
                'viewport' => $started['live']['viewport'] ?? ['width' => 1280, 'height' => 720],
            ],
        ], StatusCode::CREATED);
    }
}
