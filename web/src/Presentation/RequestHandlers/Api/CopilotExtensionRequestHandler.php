<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Agent\Application\ChromeAgentBridge;
use Agent\Application\CloudBrowserSessions;
use Assistant\Application\CopilotResolver;
use Assistant\Application\CopilotTokenService;
use Assistant\Domain\Exceptions\VisualCaptureNotEnabledException;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Conversation\Application\ExtensionCaptureIngestor;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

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
#[Route(path: '/api/copilot/ext/cloud-session', method: RequestMethod::POST)]
#[Route(path: '/api/copilot/ext/captures', method: RequestMethod::POST)]
#[Route(path: '/api/copilot/ext/agent/heartbeat', method: RequestMethod::POST)]
#[Route(path: '/api/copilot/ext/agent/commands/[uuid:cid]/result', method: RequestMethod::POST)]
class CopilotExtensionRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CopilotTokenService $tokens,
        private CopilotResolver $resolver,
        private PlanEntitlements $entitlements,
        private ?CloudBrowserSessions $cloudSessions = null,
        private ?ExtensionCaptureIngestor $captures = null,
        private ?WorkspaceMembershipRepositoryInterface $memberships = null,
        private ?ChromeAgentBridge $chromeAgent = null,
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
            $role = $this->memberships?->roleOf($workspace, $user);
            $canCreate = $role !== null && $role !== WorkspaceMembershipRole::LEARNER;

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
                    'can_capture' => $canCreate && $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_CHROME_CAPTURE),
                    'chrome_agent_enabled' => $canCreate && $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_CHROME_CAPTURE),
                    'cloud_capture_enabled' => $canCreate && $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_CLOUD_CAPTURE),
                ],
            ]);
        }

        if (str_ends_with($path, '/ext/captures')) {
            if ($this->captures === null) {
                return $this->json(['message' => 'Service de capture indisponible.'], StatusCode::SERVICE_UNAVAILABLE);
            }
            $video = $request->getUploadedFiles()['video'] ?? null;
            if (!$video instanceof UploadedFileInterface) {
                return $this->json(['message' => 'Fichier vidéo requis (champ multipart « video »).'], StatusCode::UNPROCESSABLE_ENTITY);
            }
            $parsed = (array) ($request->getParsedBody() ?? []);
            $targetUrl = is_string($parsed['target_url'] ?? null) ? $parsed['target_url'] : '';
            $title = is_string($parsed['title'] ?? null) ? $parsed['title'] : '';
            $stepsRaw = [];
            if (is_string($parsed['steps'] ?? null) && trim($parsed['steps']) !== '') {
                $decodedSteps = json_decode($parsed['steps'], true);
                if (is_array($decodedSteps)) {
                    $stepsRaw = array_values($decodedSteps);
                }
            }
            $cursorTrackRaw = null;
            $cursorFile = $request->getUploadedFiles()['cursor_track'] ?? null;
            if (
                $cursorFile instanceof UploadedFileInterface
                && $cursorFile->getError() === UPLOAD_ERR_OK
                && ($cursorFile->getSize() ?? 0) > 0
                && ($cursorFile->getSize() ?? 0) <= ExtensionCaptureIngestor::MAX_CURSOR_BYTES
            ) {
                $cursorTrackRaw = (string) $cursorFile->getStream();
            } elseif (
                is_string($parsed['cursor_track'] ?? null)
                && strlen($parsed['cursor_track']) <= ExtensionCaptureIngestor::MAX_CURSOR_BYTES
            ) {
                $cursorTrackRaw = $parsed['cursor_track'];
            }
            try {
                $ingested = $this->captures->ingest($workspace, $user, $video, $targetUrl, $title, $stepsRaw, $cursorTrackRaw);

                return $this->json(['data' => $ingested], StatusCode::CREATED);
            } catch (FeatureNotIncludedException $e) {
                return $this->json(['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'], StatusCode::FORBIDDEN);
            } catch (InvalidArgumentException $e) {
                return $this->json(['message' => ProviderNames::hide($e->getMessage())], StatusCode::UNPROCESSABLE_ENTITY);
            } catch (RuntimeException $e) {
                return $this->json(['message' => ProviderNames::hide($e->getMessage())], StatusCode::FORBIDDEN);
            } catch (\Throwable) {
                return $this->json(['message' => 'Impossible d’enregistrer cette capture.', 'code' => 'internal_error'], StatusCode::INTERNAL_SERVER_ERROR);
            }
        }

        $rawBody = (string) $request->getBody();
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : $request->getParsedBody();
        if (!is_array($decoded)) {
            $decoded = json_decode((string) json_encode($request->getParsedBody()), true);
        }
        $payload = is_array($decoded) ? $decoded : [];

        try {
            if (str_ends_with($path, '/ext/agent/heartbeat')) {
                if ($this->chromeAgent === null) {
                    return $this->json(['message' => 'Pont Chrome Agent indisponible.'], StatusCode::SERVICE_UNAVAILABLE);
                }
                $tabs = is_array($payload['tabs'] ?? null) ? $payload['tabs'] : [];
                $status = is_string($payload['status'] ?? null) ? strtolower(trim($payload['status'])) : 'online';
                $label = is_string($payload['label'] ?? null) ? $payload['label'] : null;
                $groupTitle = is_string($payload['tab_group_title'] ?? null) ? $payload['tab_group_title'] : null;
                $extVersion = is_string($payload['extension_version'] ?? null) ? $payload['extension_version'] : null;
                try {
                    $hb = $this->chromeAgent->heartbeat($workspace, $user, $tabs, $status, $label, $groupTitle, $extVersion);

                    return $this->json(['data' => $hb]);
                } catch (RuntimeException $e) {
                    return $this->json(['message' => ProviderNames::hide($e->getMessage())], StatusCode::FORBIDDEN);
                }
            }

            if (str_ends_with($path, '/result') && str_contains($path, '/ext/agent/commands/')) {
                if ($this->chromeAgent === null) {
                    return $this->json(['message' => 'Pont Chrome Agent indisponible.'], StatusCode::SERVICE_UNAVAILABLE);
                }
                $cid = (string) $request->getAttribute('cid', '');
                if ($cid === '') {
                    return $this->json(['message' => 'Identifiant de commande manquant.'], StatusCode::UNPROCESSABLE_ENTITY);
                }
                $ok = !array_key_exists('ok', $payload) || (bool) $payload['ok'];
                $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
                $errorMsg = is_string($payload['error'] ?? null) ? $payload['error'] : null;
                try {
                    $updated = $this->chromeAgent->completeCommand($workspace, $user, $cid, $ok, $result, $errorMsg);

                    return $this->json(['data' => $updated]);
                } catch (RuntimeException $e) {
                    return $this->json(['message' => ProviderNames::hide($e->getMessage())], StatusCode::FORBIDDEN);
                }
            }

            if (str_ends_with($path, '/ext/cloud-session')) {
                if ($this->cloudSessions === null) {
                    return $this->json(['message' => 'Service de sessions web cloud indisponible.'], StatusCode::SERVICE_UNAVAILABLE);
                }
                $role = $this->memberships?->roleOf($workspace, $user);
                if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
                    return $this->json(
                        ['message' => 'Seul un créateur ou administrateur peut synchroniser une session web cloud.'],
                        StatusCode::FORBIDDEN,
                    );
                }
                $targetUrl = is_string($payload['target_url'] ?? null) ? trim($payload['target_url']) : '';
                $label = is_string($payload['label'] ?? null) && trim($payload['label']) !== ''
                    ? mb_substr(trim($payload['label']), 0, 120)
                    : null;
                $storageState = is_array($payload['storage_state'] ?? null) ? $payload['storage_state'] : [];
                $session = $this->cloudSessions->importStorageState($workspace, $user, $targetUrl, $storageState, $label);

                return $this->json([
                    'data' => CloudBrowserSessions::view($session),
                    'message' => sprintf('Session synchronisée et chiffrée pour %s (30 jours).', $session->getDomain()),
                ], StatusCode::CREATED);
            }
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
