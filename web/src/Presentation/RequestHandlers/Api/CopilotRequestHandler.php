<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Assistant\Application\CopilotResolver;
use Assistant\Application\CopilotTokenService;
use Assistant\Domain\Exceptions\VisualCaptureNotEnabledException;
use Billing\Application\Services\PlanEntitlements;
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
 * Lot 16, PR 16.1 & 16.2: Live In-The-Flow Copilot resolution (`POST /api/copilot/resolve`),
 * per-step friction feedback (`POST /api/copilot/feedback`), and personal/workspace extension
 * token management (`/api/copilot/tokens`).
 */
#[Route(path: '/copilot/resolve', method: RequestMethod::POST)]
#[Route(path: '/copilot/feedback', method: RequestMethod::POST)]
#[Route(path: '/copilot/tokens', method: RequestMethod::GET)]
#[Route(path: '/copilot/tokens', method: RequestMethod::POST)]
#[Route(path: '/copilot/tokens/[uuid:tid]', method: RequestMethod::DELETE)]
class CopilotRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CopilotResolver $resolver,
        private CopilotTokenService $tokens,
        private PlanEntitlements $entitlements,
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
        $method = $request->getMethod();

        try {
            if (str_contains($path, '/copilot/tokens')) {
                $isManager = $this->ac->canManageWorkspace($user, $workspace);

                if ($method === RequestMethod::GET->value) {
                    $scopeAll = $isManager && (($request->getQueryParams()['scope'] ?? '') === 'workspace');

                    return $this->json([
                        'data' => [
                            'tokens' => $this->tokens->listTokens($workspace, $user, $scopeAll),
                            'can_manage_workspace' => $isManager,
                            'plan_enabled' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB),
                            'desktop_enabled' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_DESKTOP),
                            'allowed_domains' => $workspace->getCopilotAllowedDomains(),
                        ],
                    ]);
                }

                if ($method === RequestMethod::POST->value) {
                    $label = is_string($payload['label'] ?? null) ? trim($payload['label']) : '';
                    if ($label === '') {
                        $label = 'Extension navigateur';
                    }
                    $issued = $this->tokens->issue($workspace, $user, $label);

                    return $this->json(['data' => $issued], StatusCode::CREATED);
                }

                if ($method === RequestMethod::DELETE->value) {
                    $tid = (string) $request->getAttribute('tid');
                    if (!$this->tokens->revoke($workspace, $tid, $user, $isManager)) {
                        throw new HttpException('Clé d’extension introuvable.', StatusCode::NOT_FOUND);
                    }

                    return $this->json(['data' => ['revoked' => true]]);
                }
            }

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

                return $this->json(['data' => ['recorded' => true]]);
            }

            $result = $this->resolver->resolve($workspace, $user, $payload);

            return $this->json(['data' => $result]);
        } catch (VisualCaptureNotEnabledException $e) {
            return $this->json(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'visual_capture_not_enabled'],
                StatusCode::FORBIDDEN,
            );
        } catch (FeatureNotIncludedException $e) {
            return $this->json(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(ProviderNames::hide($e->getMessage()), StatusCode::UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(array $payload, StatusCode $status = StatusCode::OK): ResponseInterface
    {
        return (new JsonResponse($payload, $status))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
