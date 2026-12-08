<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\OnboardingRules;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Application\ScimService;
use Workspace\Application\WorkspaceSsoService;

/**
 * Lot 14, PR 14.3: Workspace SSO configuration (Entra ID / Google Workspace),
 * SCIM 2.0 bearer token management (Enterprise), and C3 automatic onboarding rules.
 */
#[Route(path: '/[uuid:id]/sso', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/sso', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/scim/tokens', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/scim/tokens', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/scim/tokens/[uuid:tid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/onboarding-rules', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/onboarding-rules', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/onboarding-rules/[uuid:rid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/privacy', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/privacy', method: RequestMethod::PUT)]
class WorkspaceIdentityRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceSsoService $sso,
        private ScimService $scim,
        private OnboardingRules $onboardingRules,
        private PlanEntitlements $entitlements,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];

        try {
            // 1. Privacy settings (Lot 14, PR 14.4: opt-in automatic PII blur, Enterprise tier)
            if (str_ends_with($path, '/privacy')) {
                $entitled = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_PII_AUTO_BLUR);
                if ($method === RequestMethod::GET->value) {
                    return new JsonResponse([
                        'data' => [
                            'entitled' => $entitled,
                            'required_tier' => PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_PII_AUTO_BLUR),
                            'auto_pii_blur' => $workspace->isAutoPiiBlur(),
                        ],
                    ], headers: ['Cache-Control' => 'no-store, private']);
                }

                $enabled = (bool) ($payload['auto_pii_blur'] ?? false);
                if ($enabled) {
                    $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_PII_AUTO_BLUR);
                }
                $workspace->setAutoPiiBlur($enabled);
                $this->em->flush();

                return new JsonResponse([
                    'data' => [
                        'entitled' => $entitled,
                        'required_tier' => PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_PII_AUTO_BLUR),
                        'auto_pii_blur' => $workspace->isAutoPiiBlur(),
                    ],
                ], headers: ['Cache-Control' => 'no-store, private']);
            }

            // 2. SSO config
            if (str_ends_with($path, '/sso')) {
                if ($method === RequestMethod::GET->value) {
                    return new JsonResponse(['data' => $this->sso->read($workspace)], headers: ['Cache-Control' => 'no-store, private']);
                }

                return new JsonResponse(
                    ['data' => $this->sso->update($workspace, $user, $payload)],
                    headers: ['Cache-Control' => 'no-store, private'],
                );
            }

            // 2. SCIM 2.0 tokens
            if (str_contains($path, '/scim/tokens')) {
                if ($method === RequestMethod::GET->value) {
                    return new JsonResponse(['data' => $this->scim->listTokens($workspace)], headers: ['Cache-Control' => 'no-store, private']);
                }
                if ($method === RequestMethod::POST->value) {
                    $label = is_string($payload['label'] ?? null) ? $payload['label'] : '';

                    return new JsonResponse(
                        ['data' => $this->scim->createToken($workspace, $user, $label)],
                        StatusCode::CREATED,
                        ['Cache-Control' => 'no-store, private'],
                    );
                }

                $this->scim->revokeToken($workspace, (string) $request->getAttribute('tid'));

                return new JsonResponse(['data' => ['revoked' => true]], headers: ['Cache-Control' => 'no-store, private']);
            }

            // 3. C3 Onboarding rules
            if ($method === RequestMethod::GET->value) {
                return new JsonResponse(
                    ['data' => $this->onboardingRules->list($workspace)],
                    headers: ['Cache-Control' => 'no-store, private'],
                );
            }
            if ($method === RequestMethod::POST->value) {
                $teamId = is_string($payload['team_id'] ?? null) ? $payload['team_id'] : null;
                $itemKind = is_string($payload['item_kind'] ?? null) ? $payload['item_kind'] : 'course';
                $itemId = is_string($payload['item_id'] ?? null) ? $payload['item_id'] : '';
                $dueDays = isset($payload['due_days']) && is_numeric($payload['due_days']) ? (int) $payload['due_days'] : null;

                return new JsonResponse(
                    ['data' => $this->onboardingRules->create($workspace, $user, $teamId, $itemKind, $itemId, $dueDays)],
                    StatusCode::CREATED,
                    ['Cache-Control' => 'no-store, private'],
                );
            }

            $this->onboardingRules->delete($workspace, (string) $request->getAttribute('rid'));

            return new JsonResponse(['data' => ['deleted' => true]], headers: ['Cache-Control' => 'no-store, private']);
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            $status = str_contains($e->getMessage(), 'introuvable')
                ? StatusCode::NOT_FOUND
                : StatusCode::UNPROCESSABLE_ENTITY;
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: $status,
                errorCode: 'invalid_identity_request',
                previous: $e,
            );
        }
    }
}
