<?php

declare(strict_types=1);

namespace Workspace\Application;

use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceSsoConfigEntity;

/**
 * Lot 14, PR 14.3: Per-workspace SSO configuration (Microsoft Entra ID / Google Workspace)
 * gated by `PlanEntitlements::FEATURE_SSO` (Pro & Enterprise tiers).
 */
final class WorkspaceSsoService
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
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
        $this->em->flush();

        return $this->read($workspace);
    }
}
