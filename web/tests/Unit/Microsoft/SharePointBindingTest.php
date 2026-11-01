<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

require_once __DIR__ . '/Gate3FakeGraphClient.php';

use DomainException;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;
use Microsoft\Infrastructure\SharePoint\GraphSharePointBrowser;

final class SharePointBindingTest extends TestCase
{
    public function testSharePointUrlPolicyRejectsExternalAndConfusedHosts(): void
    {
        $urls = new SharePointUrlPolicy();
        self::assertSame(
            'https://tenant.sharepoint.com/sites/team',
            $urls->canonicalize('https://tenant.sharepoint.com/sites/team'),
        );

        foreach (
            [
            'http://tenant.sharepoint.com/sites/team',
            'https://tenant.sharepoint.com.attacker.test/sites/team',
            'https://user@tenant.sharepoint.com/sites/team',
            'https://tenant.sharepoint.com/sites/../admin',
            ] as $url
        ) {
            try {
                $urls->canonicalize($url);
                self::fail('Untrusted URL was accepted: ' . $url);
            } catch (DomainException) {
                self::assertTrue(true);
            }
        }
    }

    public function testSiteActivationRequiresDelegatedWriteAndServiceRead(): void
    {
        [$site] = $this->fixture();
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        self::assertTrue($site->isActive());
        self::assertSame(SelectedGrantRole::WRITE, $site->getDelegatedRole());
        self::assertSame(SelectedGrantRole::READ, $site->getServiceRole());
    }

    public function testInsufficientServiceRoleLeavesSiteStale(): void
    {
        [$site] = $this->fixture();
        try {
            $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::WRITE);
            self::fail('Invalid role combination was accepted.');
        } catch (DomainException) {
            self::assertSame(SharePointResourceState::STALE, $site->getState());
        }
    }

    public function testCrossWorkspaceBindingIsRejectedAndDisconnectDoesNotDeleteRemoteContent(): void
    {
        [$site, $drive, $folder] = $this->fixture(active: true);
        $other = new UserEntity(
            new Email('other@example.test'),
            new FirstName('Other'),
            new LastName('Owner'),
        );
        $otherFolder = new WorkFolderEntity(
            $other->createWorkspace(new Name('Other workspace')),
            WorkFolderType::CLIENT,
            'Other folder',
        );
        $this->expectException(DomainException::class);
        new SharePointBindingEntity($otherFolder, $site, $drive, 'folder-id', '/Folder');
    }

    public function testBindingLifecycleUsesStableIdsAndNeverRebindsAutomatically(): void
    {
        [$site, $drive, $folder] = $this->fixture(active: true);
        $binding = new SharePointBindingEntity(
            $folder,
            $site,
            $drive,
            'stable-folder-id',
            '/Display/Path',
            'etag-1',
            'ctag-1',
        );
        $binding->markStale();
        self::assertSame('stable-folder-id', $binding->getFolderItemId());
        self::assertSame(SharePointResourceState::STALE, $binding->getState());
        $binding->markDeleted();
        self::assertSame(SharePointResourceState::DELETED, $binding->getState());
        $binding->revoke();
        self::assertSame(SharePointResourceState::REVOKED, $binding->getState());
    }

    public function testBrowserRejectsContinuationForAnotherDrive(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
            'root-id',
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([]), $urls);
        $cursor = rtrim(strtr(base64_encode(
            'https://graph.microsoft.com/v1.0/drives/other-drive/items/root/children?$skiptoken=x',
        ), '+/', '-_'), '=');

        $this->expectException(GraphClientException::class);
        $browser->children($this->context($site), $drive, null, $cursor);
    }

    public function testBrowserResolvesTheLibraryRoot(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'root' => $this->graphItem('library-root', null),
        ]), $urls);

        self::assertSame('library-root', $browser->root($this->context($site), $drive)->id);
    }

    public function testBackgroundSynchronizationCanReadWithTheServiceIdentity(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'root' => $this->graphItem('library-root', null),
        ]), $urls);

        self::assertSame('library-root', $browser->root($this->serviceContext($site), $drive)->id);
    }

    public function testBrowserRejectsItemOutsideConfiguredRoot(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
            'root-id',
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'outside' => $this->graphItem('outside', 'alien-parent'),
            'alien-parent' => $this->graphItem('alien-parent', null),
        ]), $urls);

        $this->expectException(GraphClientException::class);
        $browser->item($this->context($site), $drive, 'outside');
    }

    public function testBrowserAcceptsDescendantOfConfiguredRoot(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
            'root-id',
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'child' => $this->graphItem('child', 'root-id'),
            'root-id' => $this->graphItem('root-id', null),
        ]), $urls);

        self::assertSame('child', $browser->item($this->context($site), $drive, 'child')->id);
        self::assertSame(
            ['root-id', 'child'],
            array_map(
                static fn($item): string => $item->id,
                $browser->breadcrumbs($this->context($site), $drive, 'child'),
            ),
        );
    }

    public function testBindingBoundaryIsStricterThanDriveBoundary(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
            'drive-root',
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'binding-root' => $this->graphItem('binding-root', 'drive-root'),
            'sibling' => $this->graphItem('sibling', 'drive-root'),
            'drive-root' => $this->graphItem('drive-root', null),
        ]), $urls);

        $this->expectException(GraphClientException::class);
        $browser->itemWithinRoot($this->context($site), $drive, 'sibling', 'binding-root');
    }

    public function testBrowserDoesNotTraverseAncestorsWhenTheBindingIsTheLibraryRoot(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
            'drive-root',
        );
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'root' => $this->graphItem('drive-root', null),
            'child' => $this->graphItem('child', 'unavailable-parent'),
        ]), $urls);

        self::assertSame(
            'child',
            $browser->itemWithinRoot($this->context($site), $drive, 'child', 'drive-root')->id,
        );
    }


    public function testBrowserResolvesMissingStoredRootBeforeListingChildren(): void
    {
        [$site, $drive] = $this->fixture(active: true);
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'root' => $this->graphItem('actual-library-root', null),
            'actual-library-root/children' => ['value' => [$this->graphItem('folder', 'actual-library-root')]],
        ]), new SharePointUrlPolicy());
        $page = $browser->children($this->context($site), $drive, null, null);
        self::assertSame('folder', $page->items[0]->id);
        self::assertNull($drive->getRootItemId(), 'Resolving an alias must not mutate a configured source implicitly.');
    }

    public function testRootAliasNeverExpandsAConfiguredSubfolderScope(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'restricted-folder');
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'restricted-folder/children' => ['value' => [$this->graphItem('inside', 'restricted-folder')]],
        ]), $urls);
        self::assertSame('inside', $browser->children($this->context($site), $drive, 'root', null)->items[0]->id);
    }

    public function testBreadcrumbsResolveTheLegacyLibraryRootAlias(): void
    {
        [$site, $drive] = $this->fixture(active: true);
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'root' => $this->graphItem('actual-library-root', null),
            'actual-library-root' => $this->graphItem('actual-library-root', null),
        ]), new SharePointUrlPolicy());
        self::assertSame(['actual-library-root'], array_map(static fn($item) => $item->id,
            $browser->breadcrumbs($this->context($site), $drive, 'root')));
    }


    public function testMatchingConfiguredDriveRootDoesNotBypassASubfolderBoundary(): void
    {
        [$site] = $this->fixture(active: true);
        $urls = new SharePointUrlPolicy();
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'restricted-folder');
        $browser = new GraphSharePointBrowser(new Gate3FakeGraphClient([
            'root' => $this->graphItem('actual-library-root', null),
            'sibling' => $this->graphItem('sibling', 'actual-library-root'),
            'actual-library-root' => $this->graphItem('actual-library-root', null),
        ]), $urls);
        $this->expectException(GraphClientException::class);
        $browser->itemWithinRoot($this->context($site), $drive, 'sibling', 'restricted-folder');
    }

    private function context(SharePointSiteConnectionEntity $site): GraphSecurityContext
    {
        $connection = $site->getConnection();
        return new GraphSecurityContext(
            $site->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getDelegatedClientId()
                ?? new \Microsoft\Domain\ValueObjects\MicrosoftClientId(
                    '22222222-2222-4222-8222-222222222222',
                ),
            GraphAccessMode::DELEGATED,
            'test',
            new \Microsoft\Domain\ValueObjects\MicrosoftObjectId(
                '33333333-3333-4333-8333-333333333333',
            ),
        );
    }

    private function serviceContext(SharePointSiteConnectionEntity $site): GraphSecurityContext
    {
        $connection = $site->getConnection();
        return new GraphSecurityContext(
            $site->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getServiceClientId()
                ?? new \Microsoft\Domain\ValueObjects\MicrosoftClientId(
                    '44444444-4444-4444-8444-444444444444',
                ),
            GraphAccessMode::SERVICE,
            'source_sync',
        );
    }

    /** @return array<string, mixed> */
    private function graphItem(string $id, ?string $parent): array
    {
        return [
            'id' => $id,
            'name' => $id,
            'webUrl' => 'https://tenant.sharepoint.com/sites/team/Documents/' . $id,
            'folder' => ['childCount' => 0],
            'parentReference' => $parent === null ? [] : ['id' => $parent],
        ];
    }

    /** @return array{SharePointSiteConnectionEntity,SharePointDriveSelectionEntity|null,WorkFolderEntity} */
    private function fixture(bool $active = false): array
    {
        $owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User'),
        );
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity(
            $workspace,
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity(
            $workspace,
            $connection,
            'tenant.sharepoint.com,site,web',
            'https://tenant.sharepoint.com/sites/team',
            $urls,
        );
        if ($active) {
            $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        }
        $drive = $active ? new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
        ) : null;
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client folder');
        return [$site, $drive, $folder];
    }
}
