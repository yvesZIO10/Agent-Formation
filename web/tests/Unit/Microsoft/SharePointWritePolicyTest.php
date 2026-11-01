<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointDrive;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointPage;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\Write\SharePointWritePolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;

final class SharePointWritePolicyTest extends TestCase
{
    /** @dataProvider invalidNames */
    public function testRejectsReservedAndUnsafeNames(string $name): void
    {
        $this->expectException(DomainException::class);
        (new SharePointWritePolicy($this->gate(), $this->browser()))->assertName($name);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'reserved' => ['CON.txt'];
        yield 'separator' => ['client/report.pdf'];
        yield 'wildcard' => ['report*.pdf'];
        yield 'trailing dot' => ['report.'];
        yield 'traversal' => ['..'];
    }

    public function testDelegatedWriteWithinRootIsAllowed(): void
    {
        [$binding, $context] = $this->fixture(GraphAccessMode::DELEGATED);
        (new SharePointWritePolicy($this->gate(), $this->browser()))
            ->assertWritable($context, $binding, 'root-id', 'Deliverable.pdf');
        self::addToAssertionCount(1);
    }

    public function testReadOnlySiteCannotWrite(): void
    {
        [$binding, $context] = $this->fixture(GraphAccessMode::DELEGATED);
        $binding->getSite()->verify(SelectedGrantRole::READ, SelectedGrantRole::READ);
        $this->expectException(DomainException::class);
        (new SharePointWritePolicy($this->gate(), $this->browser()))
            ->assertWritable($context, $binding, 'root-id', 'Deliverable.pdf');
    }

    public function testServiceWriteIsRejectedBeforeGraph(): void
    {
        [$binding, $context] = $this->fixture(GraphAccessMode::SERVICE);
        $this->expectException(DomainException::class);
        (new SharePointWritePolicy($this->gate(), $this->browser()))
            ->assertWritable($context, $binding, 'root-id', 'Deliverable.pdf');
    }

    public function testWriteOutsideBindingRootIsRejected(): void
    {
        [$binding, $context] = $this->fixture(GraphAccessMode::DELEGATED);
        $this->expectException(DomainException::class);
        (new SharePointWritePolicy($this->gate(), $this->browser()))
            ->assertWritable($context, $binding, 'outside-root', 'Deliverable.pdf');
    }

    /** @return array{SharePointBindingEntity,GraphSecurityContext} */
    private function fixture(GraphAccessMode $mode): array
    {
        $actor = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $actor->createWorkspace(new Name('Enterprise'));
        $tenant = new MicrosoftTenantId('11111111-1111-4111-8111-111111111111');
        $connection = new MicrosoftTenantConnectionEntity($workspace, $tenant);
        $connection->configureGraphApplications(
            new MicrosoftClientId('22222222-2222-4222-8222-222222222222'),
            new MicrosoftClientId('33333333-3333-4333-8333-333333333333'),
            new MicrosoftClientId('44444444-4444-4444-8444-444444444444'),
        );
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($workspace, $connection, 'site-id', 'https://tenant.sharepoint.com/sites/team', $urls);
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'root-id');
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $actor);
        $binding = new SharePointBindingEntity($folder, $site, $drive, 'root-id', '/');
        $clientId = $mode === GraphAccessMode::DELEGATED ? $connection->getDelegatedClientId() : $connection->getServiceClientId();
        self::assertNotNull($clientId);
        return [$binding, new GraphSecurityContext($workspace->getId(), $connection->getId(), $tenant, $clientId, $mode, 'write', $mode === GraphAccessMode::DELEGATED ? new MicrosoftObjectId('55555555-5555-4555-8555-555555555555') : null)];
    }

    private function gate(): GraphCapabilityGateInterface
    {
        return new class implements GraphCapabilityGateInterface {
            public function assertAllowed(GraphSecurityContext $context, GraphCapability $capability): void
            {
                if ($context->mode === GraphAccessMode::SERVICE && $capability === GraphCapability::WRITE) {
                    throw new DomainException('Service is read-only.');
                }
            }
        };
    }

    private function browser(): SharePointBrowserInterface
    {
        return new class implements SharePointBrowserInterface {
            public function drives(GraphSecurityContext $context, string $siteId): array
            {
                return [new SharePointDrive('drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents')];
            }
            public function root(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive): SharePointItem
            {
                return $this->item($context, $drive, 'root-id');
            }
            public function children(
                GraphSecurityContext $context,
                SharePointDriveSelectionEntity $drive,
                ?string $parentItemId,
                ?string $continuation,
                int $limit = 50,
                ?string $boundaryRootItemId = null,
            ): SharePointPage {
                return new SharePointPage([], null, 'test');
            }
            public function item(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive, string $itemId): SharePointItem
            {
                return new SharePointItem($itemId, 'Root', true, 0, 'etag', null, new DateTimeImmutable(), 'https://tenant.sharepoint.com/sites/team/Documents', null);
            }
            public function itemWithinRoot(
                GraphSecurityContext $context,
                SharePointDriveSelectionEntity $drive,
                string $itemId,
                string $rootItemId,
            ): SharePointItem {
                if ($rootItemId !== 'root-id' || $itemId === 'outside-root') {
                    throw new DomainException('SharePoint item is unavailable.');
                }
                return $this->item($context, $drive, $itemId);
            }
            public function breadcrumbs(
                GraphSecurityContext $context,
                SharePointDriveSelectionEntity $drive,
                string $itemId,
                ?string $boundaryRootItemId = null,
            ): array {
                return [];
            }
        };
    }
}
