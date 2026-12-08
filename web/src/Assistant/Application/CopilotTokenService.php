<?php

declare(strict_types=1);

namespace Assistant\Application;

use Assistant\Domain\Entities\CopilotTokenEntity;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Status;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.2: Issues, lists, authenticates, and revokes scoped Bearer tokens (`dbx_cop_...`)
 * for the Chrome/Edge Copilot browser extension.
 *
 * Security invariants:
 * - Raw secret is returned once on creation and never persisted (SHA-256 hashed in `copilot_token`).
 * - Tokens are strictly bound to `(workspace_id, user_id)` and verified against active membership.
 * - Tokens are accepted ONLY on `/api/copilot/ext/*` endpoints and require `FEATURE_COPILOT_WEB`.
 */
class CopilotTokenService
{
    public const TOKEN_PREFIX = 'dbx_cop_';
    public const MAX_ACTIVE_PER_USER = 5;

    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private WorkspaceScope $scope,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * @return array{token:array<string,mixed>,secret:string}
     */
    public function issue(WorkspaceEntity $workspace, UserEntity $user, string $label): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB);

        $activeCount = (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM copilot_token WHERE workspace_id = ? AND user_id = ? AND revoked_at IS NULL',
            [$workspace->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($activeCount >= self::MAX_ACTIVE_PER_USER) {
            throw new InvalidArgumentException(sprintf(
                'Vous avez atteint la limite de %d clés actives pour l’extension. Révoquez une ancienne clé avant d’en créer une nouvelle.',
                self::MAX_ACTIVE_PER_USER,
            ));
        }

        $secret = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $hash = hash('sha256', $secret);
        $displayPrefix = substr($secret, 0, 14) . '…';

        $entity = new CopilotTokenEntity($workspace, $user, $label, $hash, $displayPrefix);
        $this->em->persist($entity);
        $this->em->flush();

        $this->audit->recordBestEffort(
            'copilot.token.created',
            'success',
            'user',
            (string) $user->getId()->getValue(),
            'copilot_token',
            (string) $entity->getId()->getValue(),
            (string) $workspace->getId()->getValue(),
            ['label' => $entity->getLabel(), 'prefix' => $displayPrefix],
        );

        return [
            'token' => $entity->toArray(),
            'secret' => $secret,
        ];
    }

    /**
     * Lists tokens for a user (or all workspace tokens when `$allWorkspace` is true for managers).
     *
     * @return list<array<string,mixed>>
     */
    public function listTokens(WorkspaceEntity $workspace, UserEntity $user, bool $allWorkspace = false): array
    {
        $criteria = ['workspace' => $workspace];
        if (!$allWorkspace) {
            $criteria['user'] = $user;
        }

        $rows = $this->em->getRepository(CopilotTokenEntity::class)->findBy(
            $criteria,
            ['createdAt' => 'DESC'],
            50,
        );

        return array_map(static fn (CopilotTokenEntity $t): array => $t->toArray(), $rows);
    }

    /**
     * Revokes a Copilot token. Users may revoke their own tokens; workspace managers may revoke any in the workspace.
     */
    public function revoke(
        WorkspaceEntity $workspace,
        string $tokenId,
        UserEntity $actor,
        bool $isWorkspaceManager,
    ): bool {
        if (!Uuid::isValid($tokenId)) {
            return false;
        }

        $token = $this->em->getRepository(CopilotTokenEntity::class)->findOneBy([
            'id.value' => Uuid::fromString($tokenId),
            'workspace' => $workspace,
        ]);
        if (!$token instanceof CopilotTokenEntity) {
            return false;
        }

        $isOwner = $token->getUser()->getId()->getValue()->equals($actor->getId()->getValue());
        if (!$isOwner && !$isWorkspaceManager) {
            return false;
        }

        if ($token->isActive()) {
            $token->revoke();
            $this->em->flush();

            $this->audit->recordBestEffort(
                'copilot.token.revoked',
                'success',
                'user',
                (string) $actor->getId()->getValue(),
                'copilot_token',
                (string) $token->getId()->getValue(),
                (string) $workspace->getId()->getValue(),
                ['prefix' => $token->getTokenPrefix()],
            );
        }

        return true;
    }

    /**
     * Authenticates a `Bearer dbx_cop_...` header, enters the workspace scope, verifies active membership
     * and `FEATURE_COPILOT_WEB`, and records `last_used_at`.
     */
    public function authenticateBearer(?string $authHeader): ?CopilotTokenEntity
    {
        if ($authHeader === null || !str_starts_with($authHeader, 'Bearer ')) {
            return null;
        }
        $raw = trim(substr($authHeader, 7));
        if ($raw === '' || !str_starts_with($raw, self::TOKEN_PREFIX)) {
            return null;
        }

        $hash = hash('sha256', $raw);

        /** @var CopilotTokenEntity|null $token */
        $token = $this->scope->global(function () use ($hash): ?CopilotTokenEntity {
            $found = $this->em->getRepository(CopilotTokenEntity::class)->findOneBy(['tokenHash' => $hash]);
            if (!$found instanceof CopilotTokenEntity || !$found->isActive()) {
                return null;
            }
            // Force-load workspace and user while inside global scope
            $found->getWorkspace()->getId();
            $found->getUser()->getId();

            return $found;
        });

        if ($token === null) {
            return null;
        }

        $workspace = $token->getWorkspace();
        $user = $token->getUser();

        // Enter workspace scope BEFORE checking memberships, Subscription, or PlanEntitlements
        $this->scope->enterAsWorkstation($workspace);

        // Reject suspended / inactive users immediately (e.g. SCIM deprovisioning)
        if ($user->getStatus() !== Status::ACTIVE) {
            return null;
        }

        // Verify the user is still the owner or an active member of the workspace
        if (!$workspace->hasUser($user)) {
            return null;
        }

        if (!$this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_COPILOT_WEB)) {
            return null;
        }

        $token->markUsed();
        $this->em->flush();

        return $token;
    }
}
