<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\SelectedPermissionProbe;
use Microsoft\Application\SharePoint\SharePointAuthorizationRequiredException;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointSiteCandidate;
use Microsoft\Application\SharePoint\SharePointSiteResolverInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

/**
 * Until 02/10 a site's read grants could only be declared and tested through
 * the API: a new client pasting its site address got stuck.
 */
final class SharePointSiteAuthorizationTest extends TestCase
{
    public function testPastingTheAddressDeclaresBothReadGrantsAndNamesTheOneMicrosoftHasNotGiven(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Client'));
        $connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $connection->activate();
        $resolver = $this->createMock(SharePointSiteResolverInterface::class);
        $resolver->method('byUrl')->willReturn(new SharePointSiteCandidate('tenant.sharepoint.com,site,web', 'https://tenant.sharepoint.com/sites/team', 'tenant.sharepoint.com'));
        $declared = [];
        $grants = $this->createMock(MicrosoftSelectedGrantRepositoryInterface::class);
        $grants->method('findForWorkspaceConnectionSiteAndMode')->willReturnCallback(
            static function ($ws, $c, $site, GraphAccessMode $mode) use (&$declared) { return $declared[$mode->value] ?? null; },
        );
        $grants->method('add')->willReturnCallback(static function (MicrosoftSelectedGrantEntity $grant) use (&$declared): void {
            $declared[$grant->getMode()->value] = $grant;
        });
        // Microsoft has not given the Service application this site yet.
        $graph = $this->createMock(GraphClientInterface::class);
        $graph->method('request')->willThrowException(new GraphClientException('GRAPH_FORBIDDEN', 'Forbidden.', 403));
        $service = new SharePointConnectionService(
            $resolver,
            $this->createMock(SharePointBrowserInterface::class),
            $grants,
            $this->createMock(SharePointSiteConnectionRepositoryInterface::class),
            $this->createMock(SharePointDriveSelectionRepositoryInterface::class),
            $this->createMock(SharePointBindingRepositoryInterface::class),
            new SharePointUrlPolicy(),
            $this->createMock(SharePointImportJobRepositoryInterface::class),
            $this->createMock(SharePointWriteOperationRepositoryInterface::class),
            $this->createMock(SharePointWriteAdapterInterface::class),
            $this->createMock(EntityManagerInterface::class),
            null,
            new SelectedPermissionProbe($graph),
        );
        $context = new GraphSecurityContext(
            $workspace->getId(), $connection->getId(), $connection->getTenantId(), $connection->getDelegatedClientId(),
            GraphAccessMode::DELEGATED, 'site_connect', new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );

        try {
            $service->connectSite($owner, $connection, $context, 'https://tenant.sharepoint.com/sites/team');
            self::fail('The site must not be added without the Service read grant.');
        } catch (SharePointAuthorizationRequiredException $error) {
            self::assertSame(['service'], $error->missing);
            self::assertSame('tenant.sharepoint.com,site,web', $error->siteId);
        }
        self::assertSame(['delegated', 'service'], array_keys($declared), 'both grants declared');
    }
}
