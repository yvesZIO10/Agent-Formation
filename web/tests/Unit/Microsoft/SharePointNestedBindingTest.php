<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointSiteResolverInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\SharePoint\SharePointWorkFolderAlreadyBoundException;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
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
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;

/**
 * A tree of work folders mirrors a tree of SharePoint folders only when no
 * binding in the branch imports its subfolders: otherwise a file would be
 * imported twice.
 */
final class SharePointNestedBindingTest extends TestCase
{
    private UserEntity $owner;
    private SharePointSiteConnectionEntity $site;
    private SharePointDriveSelectionEntity $drive;
    private WorkFolderEntity $client;
    private WorkFolderEntity $subfolder;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $this->owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $this->site = new SharePointSiteConnectionEntity($workspace, $connection, 'tenant.sharepoint.com,site,web', 'https://tenant.sharepoint.com/sites/team', $urls);
        $this->site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $this->drive = new SharePointDriveSelectionEntity($this->site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls);

        $this->client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme');
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Campaign'))->setParent($this->client);
        $this->subfolder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Shoot'))->setParent($project);
    }

    public function testBindingBelowAFolderThatImportsItsSubfoldersIsRefused(): void
    {
        $existing = new SharePointBindingEntity($this->client, $this->site, $this->drive, 'root-folder', '/Acme');

        $this->expectException(SharePointWorkFolderAlreadyBoundException::class);
        $this->bind([$existing], includeSubfolders: false);
    }

    public function testBindingThatImportsSubfoldersAboveAnotherBindingIsRefused(): void
    {
        $existing = new SharePointBindingEntity($this->subfolder, $this->site, $this->drive, 'shoot-folder', '/Acme/Campaign/Shoot', includeSubfolders: false);

        $this->expectException(SharePointWorkFolderAlreadyBoundException::class);
        $this->bind([$existing], includeSubfolders: true, folder: $this->client);
    }

    public function testBindingsThatLeaveOutSubfoldersNestFreely(): void
    {
        $existing = new SharePointBindingEntity($this->client, $this->site, $this->drive, 'root-folder', '/Acme', includeSubfolders: false);

        // Past the guard, the service asks SharePoint for the folder.
        $this->expectExceptionMessage('reached SharePoint');
        $this->bind([$existing], includeSubfolders: false);
    }

    /** @param list<SharePointBindingEntity> $existing */
    private function bind(array $existing, bool $includeSubfolders, ?WorkFolderEntity $folder = null): void
    {
        $bindings = $this->createMock(SharePointBindingRepositoryInterface::class);
        $bindings->method('findForWorkspaceWorkFolder')->willReturn(null);
        $bindings->method('listForWorkspaceSite')->willReturn($existing);
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('item')->willThrowException(new RuntimeException('reached SharePoint'));

        $service = new SharePointConnectionService(
            $this->createMock(SharePointSiteResolverInterface::class),
            $browser,
            $this->createMock(MicrosoftSelectedGrantRepositoryInterface::class),
            $this->createMock(SharePointSiteConnectionRepositoryInterface::class),
            $this->createMock(SharePointDriveSelectionRepositoryInterface::class),
            $bindings,
            new SharePointUrlPolicy(),
            $this->createMock(SharePointImportJobRepositoryInterface::class),
            $this->createMock(SharePointWriteOperationRepositoryInterface::class),
            $this->createMock(SharePointWriteAdapterInterface::class),
            $this->createMock(EntityManagerInterface::class),
        );
        $context = new GraphSecurityContext(
            $this->client->getWorkspace()->getId(),
            $this->site->getConnection()->getId(),
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            GraphAccessMode::DELEGATED,
            'binding',
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );

        $service->bind($this->owner, $folder ?? $this->subfolder, $this->drive, $context, 'shoot-folder', '/Acme/Campaign/Shoot', $includeSubfolders);
    }
}
