<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use Microsoft\Application\Import\SharePointContentReaderInterface;
use Microsoft\Application\Import\SharePointImportPolicy;
use Microsoft\Application\Import\SharePointImportQuota;
use Microsoft\Application\Import\SharePointImportRetryableException;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Application\Import\SharePointRagIngestionService;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointImportJobRepository;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use ReflectionClass;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class SharePointImportClaimDoctrineTest extends TestCase
{
    public function testPersistedDriveItemClaimDefersAnotherVersionAndReleasesBeforeNetwork(): void
    {
        $previous = array_intersect_key($_ENV, array_flip(['DB_DRIVER', 'SQLITE_PATH']));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';
        $em = null;
        try {
            $container = new Container();
            (new DoctrineBootstrapper(new Application($container, true),
                $this->createMock(CacheItemPoolInterface::class), dirname(__DIR__, 3) . '/src',
                sys_get_temp_dir(), true, false))->bootstrap();
            $em = $container->get(EntityManagerInterface::class);
            (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

            $actor = new UserEntity(new Email('sharepoint-claim@example.test'), new FirstName('Claim'), new LastName('Owner'));
            $workspace = $actor->getCurrentWorkspace();
            $tenant = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
            $tenant->activate();
            $urls = new SharePointUrlPolicy();
            $site = new SharePointSiteConnectionEntity($workspace, $tenant, 'site-id', 'https://tenant.sharepoint.com/sites/team', $urls);
            $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
            $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'root');
            $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Documents', $actor);
            $binding = new SharePointBindingEntity($folder, $site, $drive, 'root', '/');
            $first = new SharePointImportJobEntity($binding, $actor, 'file', 'old-etag', 'file.txt',
                'text/plain', 5, 'https://tenant.sharepoint.com/sites/team/file', null, null, 'first:0123456789abcdef');
            $second = new SharePointImportJobEntity($binding, $actor, 'file', 'new-etag', 'file.txt',
                'text/plain', 5, 'https://tenant.sharepoint.com/sites/team/file', null, null, 'second:0123456789abcdef');
            foreach ([$actor, $tenant, $site, $drive, $folder, $binding, $first, $second] as $entity) { $em->persist($entity); }
            $em->flush();
            $repository = new SharePointImportJobRepository($em);
            self::assertSame(2, $repository->countActiveForWorkspace($workspace->getId()));
            self::assertSame(2, $repository->countActiveForTenant($tenant->getTenantId()->value));
            self::assertCount(2, $repository->listActiveForWorkspaceSite($workspace->getId(), $site->getId()));
            $write = new \Microsoft\Domain\Entities\SharePointWriteOperationEntity($binding, $actor,
                \Microsoft\Domain\ValueObjects\SharePointWriteAction::CREATE_FOLDER, 'root', 'Reports', 'write:0123456789abcdef');
            $write->authorize();
            $write->start();
            $em->persist($write);
            $em->flush();
            $writes = new \Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointWriteOperationRepository($em);
            self::assertSame(1, $writes->countActiveForWorkspace($workspace->getId()));
            self::assertSame(1, $writes->countActiveForTenant($tenant->getTenantId()->value));
            self::assertCount(1, $writes->listActiveForWorkspaceSite($workspace->getId(), $site->getId()));
            $first->beginDownload();
            $em->flush();
            self::assertTrue($repository->hasProcessingForDriveItem($workspace->getId(), $drive->getId(), 'file', $second->getId()));
            self::assertFalse($repository->hasProcessingForDriveItem($workspace->getId(), $drive->getId(), 'other-file', $second->getId()));
            self::assertFalse($repository->hasProcessingForDriveItem($workspace->getId(), $drive->getId(), 'file', $first->getId()));

            $content = $this->createMock(SharePointContentReaderInterface::class);
            $content->expects(self::once())->method('download')->willReturnCallback(static function () use ($em): never {
                self::assertFalse($em->getConnection()->isTransactionActive(), 'No lock may span network I/O.');
                throw new SharePointImportRetryableException('GRAPH_UNAVAILABLE');
            });
            $service = new SharePointImportService($this->createMock(SharePointBrowserInterface::class),
                new SharePointImportPolicy(), $repository, $this->createMock(SharePointDocumentProvenanceRepositoryInterface::class),
                new SharePointImportQuota($repository), $content,
                (new ReflectionClass(SharePointRagIngestionService::class))->newInstanceWithoutConstructor(),
                (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor(),
                $this->createMock(RagRemoteDocumentRepositoryInterface::class), $em);
            $context = new GraphSecurityContext($workspace->getId(), $tenant->getId(), $tenant->getTenantId(),
                new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'), GraphAccessMode::SERVICE, 'test');
            try {
                $service->process($second, $context);
                self::fail('Another version is already active.');
            } catch (\DomainException) {
                self::assertSame(SharePointImportState::QUEUED, $second->getState());
                self::assertSame(0, $second->getAttemptCount());
                self::assertTrue($em->isOpen());
            }
            $first->fail('IMPORT_FAILED');
            $em->flush();
            try {
                $service->process($second, $context);
                self::fail('The fake download must fail transiently after claiming.');
            } catch (SharePointImportRetryableException) {
                self::assertSame(SharePointImportState::RETRY_WAIT, $second->getState());
                self::assertSame(1, $second->getAttemptCount());
                $em->refresh($second);
                self::assertSame(SharePointImportState::RETRY_WAIT, $second->getState());
            }
            // A stale successful download can see the same state in a later attempt.
            (new \ReflectionProperty($second, 'nextAttemptAt'))->setValue($second, new \DateTimeImmutable('-1 minute'));
            $second->beginDownload();
            $em->flush();
            $guard = new \Microsoft\Application\Import\SharePointImportAttemptGuard($em);
            try {
                $guard->transition($second, 1, SharePointImportState::DOWNLOADING, static fn() => $second->recordDownload(5));
                self::fail('A stale generation must not mutate the persisted job.');
            } catch (\DomainException) {
                $em->refresh($second);
                self::assertTrue($em->isOpen());
                self::assertSame(2, $second->getAttemptCount());
                self::assertSame(SharePointImportState::DOWNLOADING, $second->getState());
            }
            $second->cancel();
            $em->flush();
            try {
                $guard->transition($second, 2, SharePointImportState::DOWNLOADING, static fn() => $second->recordDownload(5));
                self::fail('Cancellation must remain authoritative.');
            } catch (\DomainException) {
                $em->refresh($second);
                self::assertTrue($em->isOpen());
                self::assertSame(SharePointImportState::CANCELLED, $second->getState());
            }        } finally {
            $em?->close();
            unset($_ENV['DB_DRIVER'], $_ENV['SQLITE_PATH']);
            $_ENV = $previous + $_ENV;
        }
    }
}
