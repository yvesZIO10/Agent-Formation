<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\CopilotDomainPolicy;
use Assistant\Application\CopilotResolver;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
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
use Shared\Domain\ProviderNames;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * Lot 16, PR 16.1 & 16.2: Workspace Copilot analytics (per-step friction stats & unanswered gaps),
 * direct creator actions (dismiss / convert to draft), and enterprise domain allowlist management
 * (`GET`/`PUT /[uuid:id]/copilot/domains`). Strictly restricted to workspace Creators, Admins, and Owners.
 */
#[Route(path: '/[uuid:id]/copilot/insights', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/copilot/domains', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/copilot/domains', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/copilot/desktop-settings', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/copilot/desktop-settings', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/copilot/gaps/[uuid:gid]/dismiss', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/copilot/gaps/[uuid:gid]/convert-draft', method: RequestMethod::POST)]
class WorkspaceCopilotInsightsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CopilotResolver $resolver,
        private PlanEntitlements $entitlements,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TEAM_READ, $user, $request->getAttribute('id'));
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();

        if (str_ends_with($path, '/copilot/insights')) {
            return $this->json(['data' => $this->resolver->insights($workspace)]);
        }

        if (str_ends_with($path, '/copilot/desktop-settings')) {
            $canManage = $this->ac->canManageWorkspace($user, $workspace);
            $entitledDesktop = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_DESKTOP);
            $autoPiiBlur = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_PII_AUTO_BLUR)
                && $workspace->isAutoPiiBlur();

            if ($method === RequestMethod::GET->value) {
                return $this->json([
                    'data' => [
                        'entitled_desktop' => $entitledDesktop,
                        'desktop_visual_opt_in' => $entitledDesktop && $workspace->isCopilotDesktopVisualOptIn(),
                        'auto_pii_blur' => $autoPiiBlur,
                        'can_manage' => $canManage,
                    ],
                ]);
            }

            if (!$canManage) {
                throw new HttpException(
                    'Seul un administrateur de l’entreprise peut modifier les réglages du Copilote Bureau Windows.',
                    StatusCode::FORBIDDEN,
                );
            }

            try {
                $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_COPILOT_DESKTOP);
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $optIn = !empty($body['desktop_visual_opt_in']);
                $workspace->setCopilotDesktopVisualOptIn($optIn);
                $this->em->flush();

                $this->audit->recordBestEffort(
                    'copilot.desktop.visual_opt_in.updated',
                    'success',
                    'user',
                    (string) $user->getId()->getValue(),
                    'workspace',
                    (string) $workspace->getId()->getValue(),
                    (string) $workspace->getId()->getValue(),
                    ['desktop_visual_opt_in' => $optIn],
                );

                return $this->json([
                    'data' => [
                        'entitled_desktop' => true,
                        'desktop_visual_opt_in' => $optIn,
                        'auto_pii_blur' => $autoPiiBlur,
                        'can_manage' => true,
                    ],
                ]);
            } catch (FeatureNotIncludedException $e) {
                return $this->json(
                    ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                    StatusCode::FORBIDDEN,
                );
            }
        }

        if (str_ends_with($path, '/copilot/domains')) {
            $canManage = $this->ac->canManageWorkspace($user, $workspace);

            if ($method === RequestMethod::GET->value) {
                return $this->json([
                    'data' => [
                        'allowed_domains' => $workspace->getCopilotAllowedDomains(),
                        'plan_enabled' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB),
                        'max_domains' => CopilotDomainPolicy::MAX_DOMAINS,
                        'can_manage' => $canManage,
                    ],
                ]);
            }

            if (!$canManage) {
                throw new HttpException('Seul un administrateur de l’entreprise peut modifier les domaines autorisés.', StatusCode::FORBIDDEN);
            }

            try {
                $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB);
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $rawDomains = is_array($body['allowed_domains'] ?? null) ? $body['allowed_domains'] : [];
                $normalized = CopilotDomainPolicy::normalizeDomainList($rawDomains);

                $workspace->setCopilotAllowedDomains($normalized);
                $this->em->flush();

                $this->audit->recordBestEffort(
                    'copilot.domains.updated',
                    'success',
                    'user',
                    (string) $user->getId()->getValue(),
                    'workspace',
                    (string) $workspace->getId()->getValue(),
                    (string) $workspace->getId()->getValue(),
                    ['count' => count($normalized), 'domains' => substr(implode(',', $normalized), 0, 256)],
                );

                return $this->json([
                    'data' => [
                        'allowed_domains' => $normalized,
                        'plan_enabled' => true,
                        'max_domains' => CopilotDomainPolicy::MAX_DOMAINS,
                        'can_manage' => true,
                    ],
                ]);
            } catch (FeatureNotIncludedException $e) {
                return $this->json(
                    ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                    StatusCode::FORBIDDEN,
                );
            } catch (InvalidArgumentException $e) {
                throw new HttpException(ProviderNames::hide($e->getMessage()), StatusCode::UNPROCESSABLE_ENTITY);
            }
        }

        $gid = (string) $request->getAttribute('gid');

        if (str_ends_with($path, '/dismiss')) {
            if (!$this->resolver->dismissGap($workspace, $gid)) {
                throw new HttpException('Question sans réponse introuvable.', StatusCode::NOT_FOUND);
            }

            return $this->json(['data' => ['dismissed' => true]]);
        }

        if (str_ends_with($path, '/convert-draft')) {
            try {
                $created = $this->resolver->convertGapToDraft($workspace, $user, $gid);
            } catch (InvalidArgumentException $e) {
                throw new HttpException($e->getMessage(), StatusCode::CONFLICT);
            }
            if ($created === null) {
                throw new HttpException('Question sans réponse introuvable.', StatusCode::NOT_FOUND);
            }

            return $this->json(['data' => $created], StatusCode::CREATED);
        }

        throw new HttpException('Route Copilote inconnue.', StatusCode::NOT_FOUND);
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
