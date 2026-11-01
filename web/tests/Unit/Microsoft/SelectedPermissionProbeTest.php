<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphResponse;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\SelectedPermissionProbe;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class SelectedPermissionProbeTest extends TestCase
{
    public function testDelegatedReadGrantMustBeExplicitlyPromotedBeforeWriteProbe(): void
    {
        $connection = $this->connection();
        $grant = new MicrosoftSelectedGrantEntity(
            $connection->getWorkspace(),
            $connection,
            $connection->getDelegatedClientId(),
            'tenant.sharepoint.com,site-id,web-id',
            GraphAccessMode::DELEGATED,
            SelectedGrantRole::READ,
        );

        $grant->requireDelegatedWrite();

        self::assertSame(SelectedGrantRole::WRITE, $grant->getRequiredRole());
        self::assertSame('pending', $grant->getState()->value);
    }

    public function testReadOnlyGrantsAllowConnectingSite(): void
    {
        $connection = $this->connection();
        $connection->activate();
        $workspace = $connection->getWorkspace();
        $grants = $this->createMock(\Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface::class);
        $grants->method('findForWorkspaceConnectionSiteAndMode')->willReturnCallback(
            function ($workspaceId, $conn, $siteId, $mode) use ($workspace, $connection) {
                $client = $mode === GraphAccessMode::DELEGATED ? $connection->getDelegatedClientId() : $connection->getServiceClientId();
                $grant = new MicrosoftSelectedGrantEntity($workspace, $connection, $client, $siteId, $mode, SelectedGrantRole::READ);
                $grant->recordProbe(SelectedGrantRole::READ);
                return $grant;
            }
        );
        $resolver = $this->createMock(\Microsoft\Application\SharePoint\SharePointSiteResolverInterface::class);
        $resolver->method('byUrl')->willReturn(new \Microsoft\Application\SharePoint\SharePointSiteCandidate('site-id', 'https://tenant.sharepoint.com/sites/team', 'tenant.sharepoint.com'));
        $sites = $this->createMock(\Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface::class);
        $sites->expects(self::once())->method('add');
        $service = new \Microsoft\Application\SharePoint\SharePointConnectionService(
            $resolver,
            $this->createMock(\Microsoft\Application\SharePoint\SharePointBrowserInterface::class), $grants, $sites,
            $this->createMock(\Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface::class),
            $this->createMock(\Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface::class),
            new \Microsoft\Application\SharePoint\SharePointUrlPolicy(),
            $this->createMock(\Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface::class),
            $this->createMock(\Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface::class),
            $this->createMock(\Microsoft\Application\Write\SharePointWriteAdapterInterface::class),
            $this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
        );
        $actor = new UserEntity(new Email('reader@example.test'), new FirstName('Read'), new LastName('Only'));
        $context = new GraphSecurityContext($workspace->getId(), $connection->getId(), $connection->getTenantId(),
            $connection->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'site_connect', new MicrosoftObjectId('55555555-5555-4555-8555-555555555555'));
        $site = $service->connectSite($actor, $connection, $context, 'https://tenant.sharepoint.com/sites/team');
        self::assertTrue($site->isActive());
        self::assertSame(SelectedGrantRole::READ, $site->getDelegatedRole());
    }

    public function testRestrictingWriteToReadRequiresFreshProof(): void
    {
        $connection = $this->connection();
        $grant = new MicrosoftSelectedGrantEntity($connection->getWorkspace(), $connection,
            $connection->getDelegatedClientId(), 'site-id', GraphAccessMode::DELEGATED, SelectedGrantRole::WRITE);
        $grant->recordProbe(SelectedGrantRole::WRITE);
        $grant->requireDelegatedRead();
        self::assertSame(SelectedGrantRole::READ, $grant->getRequiredRole());
        self::assertNull($grant->getObservedRole());
        self::assertSame('pending', $grant->getState()->value);
        $grant->recordProbe(SelectedGrantRole::READ);
        self::assertSame('verified', $grant->getState()->value);
        $grant->requireDelegatedWrite();
        self::assertSame('pending', $grant->getState()->value);
    }

    public function testDelegatedWriteIsVerifiedOnlyAfterControlledCreateAndDelete(): void
    {
        $connection = $this->connection();
        $grant = new MicrosoftSelectedGrantEntity(
            $connection->getWorkspace(),
            $connection,
            $connection->getDelegatedClientId(),
            'tenant.sharepoint.com,site-id,web-id',
            GraphAccessMode::DELEGATED,
            SelectedGrantRole::WRITE,
        );
        $client = new class implements GraphClientInterface {
            /** @var list<GraphRequest> */
            public array $requests = [];

            public function request(
                GraphSecurityContext $context,
                GraphCapability $capability,
                GraphRequest $request,
            ): GraphResponse {
                TestCase::assertSame(GraphCapability::WRITE, $capability);
                $this->requests[] = $request;
                if ($request->method === 'GET') {
                    return new GraphResponse(200, [], '{"id":"root-item"}', 'root-correlation');
                }
                if ($request->method === 'POST') {
                    return new GraphResponse(201, [], '{"id":"probe-item"}', 'create-correlation');
                }

                return new GraphResponse(204, [], '', 'delete-correlation');
            }

            public function paginate(
                GraphSecurityContext $context,
                GraphCapability $capability,
                GraphRequest $request,
                int $maxPages = 20,
                int $maxItems = 1000,
            ): array {
                return [];
            }
        };

        $result = (new SelectedPermissionProbe($client))->probe(new GraphSecurityContext(
            $connection->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getDelegatedClientId() ?? throw new \LogicException(),
            GraphAccessMode::DELEGATED,
            'permission_probe',
            new MicrosoftObjectId('22222222-2222-4222-8222-222222222222'),
        ), $grant);

        self::assertSame('write_verified', $result->reason);
        self::assertSame('verified', $grant->getState()->value);
        self::assertSame(
            ['GET', 'POST', 'DELETE'],
            array_map(static fn (GraphRequest $request): string => $request->method, $client->requests),
        );
        self::assertSame(
            '/v1.0/sites/tenant.sharepoint.com%2Csite-id%2Cweb-id/drive/root?$select=id',
            $client->requests[0]->pathOrNextLink,
        );
        self::assertSame(
            '/v1.0/sites/tenant.sharepoint.com%2Csite-id%2Cweb-id/drive/items/root-item/children',
            $client->requests[1]->pathOrNextLink,
        );
        self::assertSame(
            '/v1.0/sites/tenant.sharepoint.com%2Csite-id%2Cweb-id/drive/items/probe-item',
            $client->requests[2]->pathOrNextLink,
        );
    }

    public function testDelegatedWriteReportsWhenTheSiteGrantCannotResolveTheLibraryRoot(): void
    {
        [$connection, $grant, $context] = $this->writeProbeFixture();
        $client = new class implements GraphClientInterface {
            public function request(
                GraphSecurityContext $context,
                GraphCapability $capability,
                GraphRequest $request,
            ): GraphResponse {
                throw new GraphClientException('GRAPH_PERMISSION_DENIED', 'Denied.', 403);
            }

            public function paginate(
                GraphSecurityContext $context,
                GraphCapability $capability,
                GraphRequest $request,
                int $maxPages = 20,
                int $maxItems = 1000,
            ): array {
                return [];
            }
        };

        $result = (new SelectedPermissionProbe($client))->probe($context, $grant);

        self::assertSame('write_root_permission_denied', $result->reason);
        self::assertSame('pending', $grant->getState()->value);
    }

    public function testDelegatedWriteReportsWhenTheUserCannotCreateTheProbeFolder(): void
    {
        [$connection, $grant, $context] = $this->writeProbeFixture();
        $client = new class implements GraphClientInterface {
            public function request(
                GraphSecurityContext $context,
                GraphCapability $capability,
                GraphRequest $request,
            ): GraphResponse {
                if ($request->method === 'GET') {
                    return new GraphResponse(200, [], '{"id":"root-item"}', 'root-correlation');
                }

                throw new GraphClientException('GRAPH_PERMISSION_DENIED', 'Denied.', 403);
            }

            public function paginate(
                GraphSecurityContext $context,
                GraphCapability $capability,
                GraphRequest $request,
                int $maxPages = 20,
                int $maxItems = 1000,
            ): array {
                return [];
            }
        };

        $result = (new SelectedPermissionProbe($client))->probe($context, $grant);

        self::assertSame('write_create_permission_denied', $result->reason);
        self::assertSame('pending', $grant->getState()->value);
    }

    /**
     * @return array{MicrosoftTenantConnectionEntity, MicrosoftSelectedGrantEntity, GraphSecurityContext}
     */
    private function writeProbeFixture(): array
    {
        $connection = $this->connection();
        $grant = new MicrosoftSelectedGrantEntity(
            $connection->getWorkspace(),
            $connection,
            $connection->getDelegatedClientId(),
            'tenant.sharepoint.com,site-id,web-id',
            GraphAccessMode::DELEGATED,
            SelectedGrantRole::WRITE,
        );
        $context = new GraphSecurityContext(
            $connection->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getDelegatedClientId() ?? throw new \LogicException(),
            GraphAccessMode::DELEGATED,
            'permission_probe',
            new MicrosoftObjectId('22222222-2222-4222-8222-222222222222'),
        );

        return [$connection, $grant, $context];
    }

    private function connection(): MicrosoftTenantConnectionEntity
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity(
            $workspace,
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $connection->activate();
        return $connection;
    }
}
