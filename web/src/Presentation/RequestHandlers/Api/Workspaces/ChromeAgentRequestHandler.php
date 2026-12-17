<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\ChromeAgentBridge;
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
 * Creator UI endpoints for the local Chrome Agent (grouped "DemoBox" tabs):
 * - GET  /api/workspaces/{id}/chrome-agent          -> live connection status + grouped tabs + recent commands
 * - POST /api/workspaces/{id}/chrome-agent/commands -> dispatch a safe command to the creator's own Chrome
 */
#[Route(path: '/[uuid:id]/chrome-agent', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/chrome-agent/commands', method: RequestMethod::POST)]
class ChromeAgentRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private ChromeAgentBridge $bridge,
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
            return new JsonResponse([
                'data' => $this->bridge->statusFor($workspace, $user),
            ]);
        }

        $this->validator->validateRequest($request, [
            'action' => 'required|string|max:40',
            'wait' => 'nullable|boolean',
        ]);

        $raw = json_decode((string) json_encode($request->getParsedBody(), JSON_THROW_ON_ERROR), true);
        $body = is_array($raw) ? $raw : [];
        $action = (string) ($body['action'] ?? '');
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $wait = !empty($body['wait']);

        try {
            if ($wait) {
                $result = $this->bridge->dispatchAndWait($workspace, $user, $action, $payload, 10_000);

                return new JsonResponse(['data' => $result], StatusCode::OK);
            }

            $cmd = $this->bridge->enqueueCommand($workspace, $user, $action, $payload, true);

            return new JsonResponse([
                'data' => ChromeAgentBridge::viewCommand($cmd),
            ], StatusCode::CREATED);
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_chrome_command',
                previous: $e,
            );
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::CONFLICT,
                errorCode: 'chrome_agent_offline',
                previous: $e,
            );
        }
    }
}
