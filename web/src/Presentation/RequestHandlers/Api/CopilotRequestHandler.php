<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Assistant\Application\CopilotResolver;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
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
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.1: Live In-The-Flow Copilot resolution (`POST /api/copilot/resolve`) and
 * per-step friction feedback (`POST /api/copilot/feedback`). Strictly workspace-scoped via
 * the active workspace header and plan-gated (`FEATURE_COPILOT_WEB` / `FEATURE_COPILOT_DESKTOP`).
 */
#[Route(path: '/copilot/resolve', method: RequestMethod::POST)]
#[Route(path: '/copilot/feedback', method: RequestMethod::POST)]
class CopilotRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CopilotResolver $resolver,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $user,
            $request->getAttribute(WorkspaceEntity::class),
        );

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];
        $path = $request->getUri()->getPath();

        try {
            if (str_ends_with($path, '/copilot/feedback')) {
                $signatureId = is_string($payload['signature_id'] ?? null) ? trim($payload['signature_id']) : '';
                if ($signatureId === '') {
                    throw new HttpException('Le paramètre signature_id est requis.', StatusCode::UNPROCESSABLE_ENTITY);
                }
                $stuck = !empty($payload['stuck']);
                $ok = $this->resolver->recordStepFeedback($workspace, $signatureId, $stuck);
                if (!$ok) {
                    throw new HttpException('Étape Copilote introuvable.', StatusCode::NOT_FOUND);
                }

                return (new JsonResponse(['data' => ['recorded' => true]]))
                    ->withHeader('Cache-Control', 'no-store, private')
                    ->withHeader('X-Content-Type-Options', 'nosniff');
            }

            $result = $this->resolver->resolve($workspace, $user, $payload);

            return (new JsonResponse(['data' => $result]))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        } catch (FeatureNotIncludedException $e) {
            return (new JsonResponse(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            ))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        } catch (InvalidArgumentException $e) {
            throw new HttpException(ProviderNames::hide($e->getMessage()), StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
