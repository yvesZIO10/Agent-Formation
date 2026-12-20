<?php

declare(strict_types=1);

namespace Workspace\Application;

use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\OnboardingRules;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Entities\WorkspaceSsoConfigEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\ValueObjects\WorkspaceMembershipStatus;

/**
 * Lot 14, PR 14.3: Per-workspace SSO configuration (Microsoft Entra ID / Google Workspace),
 * password-login enforcement (`enforce_sso` with owner break-glass), and federated login
 * auto-provisioning (`allowed_domains`, `tenant_id`, `default_role` + C3 onboarding rules).
 */
final class WorkspaceSsoService
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private WorkspaceScope $scope,
        private OnboardingRules $onboardingRules,
    ) {
    }

    /** @return array<string,mixed> */
    public function read(WorkspaceEntity $workspace): array
    {
        $entitled = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_SSO);
        $config = $this->em->getRepository(WorkspaceSsoConfigEntity::class)->findOneBy([
            'workspace' => $workspace,
        ]);

        return [
            'entitled' => $entitled,
            'required_tier' => PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_SSO),
            'provider' => $config?->getProvider() ?? WorkspaceSsoConfigEntity::PROVIDER_MICROSOFT,
            'enabled' => $config?->isEnabled() ?? false,
            'tenant_id' => $config?->getTenantId(),
            'allowed_domains' => $config?->getAllowedDomains() ?? [],
            'enforce_sso' => $config?->isEnforceSso() ?? false,
            'default_role' => $config?->getDefaultRole() ?? 'learner',
            'updated_at' => $config?->getUpdatedAt()->getTimestamp(),
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function update(WorkspaceEntity $workspace, UserEntity $actor, array $payload): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_SSO);

        $config = $this->em->getRepository(WorkspaceSsoConfigEntity::class)->findOneBy([
            'workspace' => $workspace,
        ]);
        if ($config === null) {
            $config = new WorkspaceSsoConfigEntity($workspace);
            $this->em->persist($config);
        }

        $provider = is_string($payload['provider'] ?? null) ? $payload['provider'] : $config->getProvider();
        $enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : $config->isEnabled();
        $tenantId = array_key_exists('tenant_id', $payload)
            ? (is_string($payload['tenant_id']) ? $payload['tenant_id'] : null)
            : $config->getTenantId();
        $rawDomains = $payload['allowed_domains'] ?? $config->getAllowedDomains();
        $domains = is_array($rawDomains)
            ? array_values(array_filter(array_map(static fn(mixed $d): string => is_string($d) ? $d : '', $rawDomains)))
            : [];
        $enforceSso = array_key_exists('enforce_sso', $payload) ? (bool) $payload['enforce_sso'] : $config->isEnforceSso();
        $defaultRole = is_string($payload['default_role'] ?? null) ? $payload['default_role'] : $config->getDefaultRole();

        $config->configure($provider, $enabled, $tenantId, $domains, $enforceSso, $defaultRole, $actor);

        // Prevent cross-tenant domain hijacking: each corporate domain may only be claimed by one workspace.
        $claimed = $config->getAllowedDomains();
        if ($claimed !== []) {
            $conflict = $this->scope->global(function () use ($workspace, $claimed): ?string {
                /** @var list<WorkspaceSsoConfigEntity> $allConfigs */
                $allConfigs = $this->em->getRepository(WorkspaceSsoConfigEntity::class)->findAll();
                foreach ($allConfigs as $other) {
                    if ($other->getWorkspace()->getId()->equals($workspace->getId())) {
                        continue;
                    }
                    foreach ($claimed as $dom) {
                        if (in_array($dom, $other->getAllowedDomains(), true)) {
                            return $dom;
                        }
                    }
                }

                return null;
            });
            if ($conflict !== null) {
                throw new InvalidArgumentException("Le domaine « {$conflict} » est déjà configuré par une autre organisation.");
            }
        }

        $this->em->flush();

        return $this->read($workspace);
    }

    /**
     * Checks whether password login must be rejected for `$user` because a workspace they actively belong to
     * (or whose proven `allowed_domains` match their email) enforces SSO (`enforce_sso = true`).
     * Platform admins and workspace owners retain break-glass password access to prevent cross-tenant or accidental lockout.
     */
    public function isPasswordLoginBlocked(UserEntity $user): ?string
    {
        // A platform super-admin keeps the password: no company locks them out.
        if ($user->isAdmin()) {
            return null;
        }
        $email = strtolower(trim($user->getEmail()->value));
        $domain = str_contains($email, '@') ? substr($email, strpos($email, '@') + 1) : '';

        return $this->scope->global(function () use ($user, $domain): ?string {
            /** @var list<WorkspaceSsoConfigEntity> $configs */
            $configs = $this->em->getRepository(WorkspaceSsoConfigEntity::class)->findBy([
                'enabled' => true,
                'enforceSso' => true,
            ]);

            foreach ($configs as $config) {
                $ws = $config->getWorkspace();
                // Owner break-glass: never lock the workspace owner out of their own account.
                if ($ws->getOwner()->getId()->equals($user->getId())) {
                    continue;
                }
                if (!$this->entitlements->enabled($ws, PlanEntitlements::FEATURE_SSO)) {
                    continue;
                }

                // Match either a proven domain owned by this workspace or an active membership (prevents unverified cross-tenant DoS).
                $domainMatches = $domain !== ''
                    && in_array($domain, $config->getAllowedDomains(), true)
                    && in_array($domain, $config->provenDomains(), true);
                $isMember = false;
                if (!$domainMatches) {
                    $m = $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
                        'workspace' => $ws,
                        'user' => $user,
                        'status' => WorkspaceMembershipStatus::ACTIVE,
                    ]);
                    $isMember = $m !== null;
                }
                if (!$domainMatches && !$isMember) {
                    continue;
                }
                $providerName = $config->getProvider() === WorkspaceSsoConfigEntity::PROVIDER_GOOGLE
                    ? 'Google Workspace'
                    : 'Microsoft Entra ID';

                return "La connexion par SSO ({$providerName}) est exigée par votre organisation.";
            }

            return null;
        });
    }

    /**
     * Auto-provisions `$user` into any SSO-enabled workspace matching `$provider`, a proven `allowed_domains`
     * entry (and, for Entra, the configured `tenant_id`), assigns `default_role` while a seat is free, and
     * triggers C3 onboarding rules.
     *
     * @return int Number of workspaces joined or updated
     */
    public function applyOnFederatedLogin(UserEntity $user, string $provider, ?string $tenantId = null): int
    {
        $prov = strtolower(trim($provider));
        // An address nobody confirmed proves no domain: it joins nothing.
        if (!in_array($prov, WorkspaceSsoConfigEntity::PROVIDERS, true) || !$user->hasVerifiedContactEmail()) {
            return 0;
        }
        $email = strtolower(trim($user->getEmail()->value));
        $domain = str_contains($email, '@') ? substr($email, strpos($email, '@') + 1) : '';
        if ($domain === '') {
            return 0;
        }

        return $this->scope->global(function () use ($user, $prov, $domain, $tenantId): int {
            $resolvedTid = $tenantId;
            if ($prov === WorkspaceSsoConfigEntity::PROVIDER_MICROSOFT && $resolvedTid === null) {
                $fed = $this->em->getRepository(FederatedIdentityEntity::class)->findOneBy([
                    'provider' => 'microsoft',
                    'user' => $user,
                ]);
                if ($fed !== null && str_contains($fed->getSubject(), ':')) {
                    $resolvedTid = explode(':', $fed->getSubject(), 2)[0];
                }
            }

            /** @var list<WorkspaceSsoConfigEntity> $configs */
            $configs = $this->em->getRepository(WorkspaceSsoConfigEntity::class)->findBy([
                'provider' => $prov,
                'enabled' => true,
            ]);

            $joined = 0;
            foreach ($configs as $config) {
                $ws = $config->getWorkspace();
                if (!$this->entitlements->enabled($ws, PlanEntitlements::FEATURE_SSO)) {
                    continue;
                }
                if (
                    !in_array($domain, $config->getAllowedDomains(), true)
                    || !in_array($domain, $config->provenDomains(), true)
                ) {
                    continue;
                }
                // Entra: only an identity of the configured tenant joins; with no tenant set, nobody joins by itself.
                if (
                    $prov === WorkspaceSsoConfigEntity::PROVIDER_MICROSOFT
                    && ($config->getTenantId() === null || $resolvedTid === null || !hash_equals($config->getTenantId(), $resolvedTid))
                ) {
                    continue;
                }

                if ($ws->getOwner()->getId()->equals($user->getId())) {
                    continue;
                }
                $membership = $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
                    'workspace' => $ws,
                    'user' => $user,
                ]);
                if ($membership === null) {
                    $role = $config->getDefaultRole() === 'creator'
                        ? WorkspaceMembershipRole::CREATOR
                        : WorkspaceMembershipRole::LEARNER;
                    // A join takes a seat, as an invitation does: none free, no join.
                    if (!$ws->hasRoomForMember($role)) {
                        continue;
                    }
                    $origin = $prov === WorkspaceSsoConfigEntity::PROVIDER_MICROSOFT
                        ? WorkspaceMembershipOrigin::MICROSOFT
                        : WorkspaceMembershipOrigin::LOCAL;
                    $membership = new WorkspaceMembershipEntity($ws, $user, $role, $origin);
                    $this->em->persist($membership);
                    if ($user->getCurrentWorkspace()?->isPersonal() !== false) {
                        $user->setCurrentWorkspace($ws);
                    }
                    $this->em->flush();
                    $joined++;
                } elseif ($membership->getStatus() !== WorkspaceMembershipStatus::ACTIVE) {
                    // Suspended/revoked user stays blocked until reactivated by admin/SCIM.
                    continue;
                }

                $this->onboardingRules->applyForUser($ws, $user, null);
            }

            return $joined;
        });
    }
}
