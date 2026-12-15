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
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;

/**
 * Lot 16, PR 16.2: Dedicated Bearer-authenticated endpoints for the Chrome/Edge Manifest V3
 * Copilot extension (`/api/copilot/ext/config`, `/api/copilot/ext/resolve`, `/api/copilot/ext/feedback`).
 *
 * Authenticated strictly via scoped SHA-256 hashed tokens (`dbx_cop_...`). Never accepts cookies
 * (zero CSRF surface) and enforces enterprise domain allowlist + zero-screenshot privacy policy.
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/api/copilot/ext/config', method: RequestMethod::GET)]
#[Route(path: '/api/copilot/ext/resolve', method: RequestMethod::POST)]
#[Route(path: '/api/copilot/ext/feedback', method: RequestMethod::POST)]
class CopilotExtensionRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CopilotTokenService $tokens,
        private CopilotResolver $resolver,
        private PlanEntitlements $entitlements,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $token = $this->tokens->authenticateBearer($authHeader !== '' ? $authHeader : null);
        if ($token === null) {
            return $this->json(
                ['message' => 'Clé d’extension Copilote invalide, révoquée ou forfait Pro/Entreprise requis.'],
                StatusCode::UNAUTHORIZED,
            );
        }

        $workspace = $token->getWorkspace();
        $user = $token->getUser();
        $path = $request->getUri()->getPath();

        if (str_ends_with($path, '/ext/config')) {
            $desktopEnabled = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_DESKTOP);
            $autoPiiBlur = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_PII_AUTO_BLUR)
                && $workspace->isAutoPiiBlur();

            return $this->json([
                'data' => [
                    'workspace_id' => (string) $workspace->getId()->getValue(),
                    'workspace_name' => $workspace->getName()->value,
                    'plan_enabled' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB),
                    'desktop_enabled' => $desktopEnabled,
                    'desktop_visual_opt_in' => $desktopEnabled && $workspace->isCopilotDesktopVisualOptIn(),
                    'auto_pii_blur' => $autoPiiBlur,
                    'allowed_domains' => $workspace->getCopilotAllowedDomains(),
                    'token_label' => $token->getLabel(),
                ],
            ]);
        }

        $rawBody = (string) $request->getBody();
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : $request->getParsedBody();
        if (!is_array($decoded)) {
            $decoded = json_decode((string) json_encode($request->getParsedBody()), true);
        }
        $payload = is_array($decoded) ? $decoded : [];

        try {
            if (str_ends_with($path, '/ext/feedback')) {
                $signatureId = is_string($payload['signature_id'] ?? null) ? trim($payload['signature_id']) : '';
                if ($signatureId === '') {
                    return $this->json(['message' => 'Le paramètre signature_id est requis.'], StatusCode::UNPROCESSABLE_ENTITY);
                }
                $stuck = !empty($payload['stuck']);
                $ok = $this->resolver->recordStepFeedback($workspace, $signatureId, $stuck);
                if (!$ok) {
                    return $this->json(['message' => 'Étape Copilote introuvable.'], StatusCode::NOT_FOUND);
                }

                return $this->json(['data' => ['recorded' => true]]);
            }

            $channel = strtolower(trim((string) ($payload['channel'] ?? 'web')));
            if ($channel === 'desktop') {
                $payload['channel'] = 'desktop';
                $result = $this->resolver->resolve($workspace, $user, $payload);

                return $this->json(['data' => $result]);
            }

            // Browser extension channel strictly enforces enterprise domain allowlist (and forbids visual capture)
            $payload['channel'] = 'web';
            $result = $this->resolver->resolveForExtension($workspace, $user, $payload);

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
            return $this->json(
                ['message' => ProviderNames::hide($e->getMessage())],
                StatusCode::UNPROCESSABLE_ENTITY,
            );
        } catch (\Throwable) {
            return $this->json(
                ['message' => 'Une erreur interne est survenue.', 'code' => 'internal_error'],
                StatusCode::INTERNAL_SERVER_ERROR,
            );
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
