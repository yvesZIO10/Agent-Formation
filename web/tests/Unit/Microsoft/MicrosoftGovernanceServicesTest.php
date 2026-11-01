<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Governance\MicrosoftConfigurationDriftDetector;
use Microsoft\Application\Governance\TenantConnectionHealthService;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftGovernanceServicesTest extends TestCase
{
    public function testHealthyConnectionRequiresBothExactSelectedRolesAndUsableDelegatedCredential(): void
    {
        [$connection, $identity] = $this->fixture();
        $delegated = new MicrosoftSelectedGrantEntity($connection->getWorkspace(), $connection, $connection->getDelegatedClientId(), 'site-id', GraphAccessMode::DELEGATED, SelectedGrantRole::WRITE);
        $delegated->recordProbe(SelectedGrantRole::WRITE);
        $service = new MicrosoftSelectedGrantEntity($connection->getWorkspace(), $connection, $connection->getServiceClientId(), 'site-id', GraphAccessMode::SERVICE, SelectedGrantRole::READ);
        $service->recordProbe(SelectedGrantRole::READ);
        $credential = new DelegatedCredentialEntity($connection->getWorkspace(), $connection, $identity, $connection->getDelegatedClientId());
        $site = new SharePointSiteConnectionEntity($connection->getWorkspace(), $connection, 'site-id', 'https://tenant.sharepoint.com/sites/team', new SharePointUrlPolicy());
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $health = new TenantConnectionHealthService($this->identities([$identity]), $this->credentials([$credential]), $this->grants([$delegated, $service]), $this->sites([$site]));
        self::assertSame('healthy', $health->inspect($connection)['status']);
        self::assertSame([], (new MicrosoftConfigurationDriftDetector($this->grants([$delegated, $service])))->detect($connection));
    }

    public function testMissingServiceReadGrantIsActionRequiredWithoutLeakingTenant(): void
    {
        [$connection, $identity] = $this->fixture();
        $health = new TenantConnectionHealthService($this->identities([$identity]), $this->credentials([]), $this->grants([]), $this->sites([]));
        $report = $health->inspect($connection);
        self::assertSame('action_required', $report['status']);
        self::assertContains('verify_selected_site_grants', $report['actions_required']);
        self::assertStringNotContainsString($connection->getTenantId()->value, json_encode($report, JSON_THROW_ON_ERROR));
    }

    /** @return array{MicrosoftTenantConnectionEntity,MicrosoftWorkspaceIdentityEntity} */
    private function fixture(): array
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->configureGraphApplications(new MicrosoftClientId('22222222-2222-4222-8222-222222222222'), new MicrosoftClientId('33333333-3333-4333-8333-333333333333'), new MicrosoftClientId('44444444-4444-4444-8444-444444444444'));
        $connection->activate();
        $managed = UserEntity::microsoftManaged(new FirstName('Managed'), new LastName('User'));
        $identity = new MicrosoftWorkspaceIdentityEntity($workspace, $connection, $managed, new MicrosoftObjectId('55555555-5555-4555-8555-555555555555'));
        return [$connection, $identity];
    }

    /** @param list<MicrosoftWorkspaceIdentityEntity> $items */
    private function identities(array $items): MicrosoftWorkspaceIdentityRepositoryInterface
    {
        return new class ($items) implements MicrosoftWorkspaceIdentityRepositoryInterface {
            public function __construct(private array $items)
            {
            }
            public function add(MicrosoftWorkspaceIdentityEntity $identity): void
            {
            }
            public function findForWorkspaceConnectionAndObject(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, MicrosoftObjectId $objectId): ?MicrosoftWorkspaceIdentityEntity
            {
                return null;
            }
            public function findForWorkspaceAndId(Id $workspaceId, Id $identityId): ?MicrosoftWorkspaceIdentityEntity
            {
                return null;
            }
            public function findForWorkspaceConnectionAndUser(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, UserEntity $user): ?MicrosoftWorkspaceIdentityEntity
            {
                return null;
            }
            public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array
            {
                return $this->items;
            }
        };
    }
    /** @param list<DelegatedCredentialEntity> $items */
    private function credentials(array $items): DelegatedCredentialRepositoryInterface
    {
        return new class ($items) implements DelegatedCredentialRepositoryInterface {
            public function __construct(private array $items)
            {
            }
            public function add(DelegatedCredentialEntity $credential): void
            {
            }
            public function findForWorkspaceAndId(Id $workspaceId, Id $credentialId): ?DelegatedCredentialEntity
            {
                return null;
            }
            public function findForWorkspaceIdentityAndApplication(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, MicrosoftWorkspaceIdentityEntity $identity, MicrosoftClientId $clientId): ?DelegatedCredentialEntity
            {
                return null;
            }
            public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array
            {
                return $this->items;
            }
        };
    }
    /** @param list<MicrosoftSelectedGrantEntity> $items */
    private function grants(array $items): MicrosoftSelectedGrantRepositoryInterface
    {
        return new class ($items) implements MicrosoftSelectedGrantRepositoryInterface {
            public function __construct(private array $items)
            {
            }
            public function add(MicrosoftSelectedGrantEntity $grant): void
            {
            }
            public function findForWorkspaceAndId(Id $workspaceId, Id $grantId): ?MicrosoftSelectedGrantEntity
            {
                return null;
            }
            public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array
            {
                return $this->items;
            }
            public function findForWorkspaceConnectionSiteAndMode(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, string $siteId, GraphAccessMode $mode): ?MicrosoftSelectedGrantEntity
            {
                return null;
            }
        };
    }
    /** @param list<SharePointSiteConnectionEntity> $items */
    private function sites(array $items): SharePointSiteConnectionRepositoryInterface
    {
        return new class ($items) implements SharePointSiteConnectionRepositoryInterface {
            public function __construct(private array $items)
            {
            }
            public function add(SharePointSiteConnectionEntity $site): void
            {
            }
            public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointSiteConnectionEntity
            {
                return null;
            }
            public function findForWorkspaceConnectionAndSite(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, string $siteId): ?SharePointSiteConnectionEntity
            {
                return null;
            }
            public function listForWorkspaceConnection(Id $workspaceId, MicrosoftTenantConnectionEntity $connection): array
            {
                return $this->items;
            }
        };
    }
}
