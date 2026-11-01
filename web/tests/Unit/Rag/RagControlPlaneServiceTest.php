<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\Options\SaveOptionsRequestHandler;
use Rag\Application\Contracts\RagDocumentAccessPolicyInterface;
use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\RagControlPlaneService;
use Rag\Application\Services\ReingestSharePointProvenanceService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use ReflectionClass;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class RagControlPlaneServiceTest extends TestCase
{
    private string|false $oldApiVersion;
    private string|false $oldEnabled;
    private string|false $oldReferenceKey;
    private string|false $oldRegion;

    protected function setUp(): void
    {
        $this->oldApiVersion = getenv('PINECONE_API_VERSION');
        $this->oldEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        $this->oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        $this->oldRegion = getenv('PINECONE_REGION');
        putenv('PINECONE_API_VERSION=2026-04');
        putenv('PINECONE_GLOBAL_ENABLED=true');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        putenv('PINECONE_REGION=eu');
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment('PINECONE_API_VERSION', $this->oldApiVersion);
        $this->restoreEnvironment('PINECONE_GLOBAL_ENABLED', $this->oldEnabled);
        $this->restoreEnvironment('PINECONE_REFERENCE_KEY', $this->oldReferenceKey);
        $this->restoreEnvironment('PINECONE_REGION', $this->oldRegion);
    }

    public function testPlatformDiagnosticsNeverExposeCredentialOrProviderAddress(): void
    {
        [$owner, $workspace] = $this->workspace();
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, ['context_api' => true]);
        $connection->markReady();
        $assistant = new RagAssistantBindingEntity(
            $connection,
            'avw-sensitive-remote-name',
            'https://sensitive-data-host.pinecone.io',
        );
        $assistant->markReady();
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('listAll')->willReturn([$connection]);
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('listAll')->willReturn([$assistant]);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);
        $usage->method('sumAllSince')->willReturnCallback(
            static fn (DateTimeImmutable $since, string $unit): int => match ($unit) {
                'query' => 12,
                'ingestion_unit' => 7,
                default => 0,
            },
        );
        $service = $this->service($connections, $assistants, $documents, $usage);

        $status = $service->platformStatus();
        $serialized = json_encode($status);

        self::assertTrue($status['ready']);
        self::assertSame(12, $status['usage_30d']['context_queries']);
        self::assertStringNotContainsString('test-only-provider-api-key', (string) $serialized);
        self::assertStringNotContainsString('avw-sensitive-remote-name', (string) $serialized);
        self::assertStringNotContainsString('pinecone.io', (string) $serialized);
        // Since 02/10 the platform admin sees which workspace a row is (its
        // name and a link to its admin page): provider-side identifiers above
        // stay hidden, the local workspace id is already on that admin page.
        self::assertSame((string) $workspace->getId(), $status['workspaces'][0]['workspace_id']);
        self::assertSame($owner, $workspace->getOwner());
    }

    public function testWorkspaceActivationOnlyPersistsLocalConfiguration(): void
    {
        [, $workspace] = $this->workspace();
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn(null);
        $connections->expects(self::once())->method('add');
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');
        $service = $this->service(
            $connections,
            $assistants,
            $documents,
            $usage,
            $entityManager,
        );

        $connection = $service->configureWorkspace($workspace, true);

        self::assertTrue($connection->isEnabled());
        self::assertSame('eu', $connection->getRegion());
        self::assertTrue($connection->getFeatureFlags()['context_api']);
        self::assertFalse($connection->getFeatureFlags()['sharepoint_effective_access_v2']);
    }

    public function testWorkspaceActivationPreservesSecurityApproval(): void
    {
        [, $workspace] = $this->workspace();
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, [
            'context_api' => true,
            'sharepoint_effective_access_v2' => true,
        ]);
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');
        $service = $this->service(
            $connections,
            $this->createMock(RagAssistantBindingRepositoryInterface::class),
            $this->createMock(RagRemoteDocumentRepositoryInterface::class),
            $this->createMock(RagUsageMetricRepositoryInterface::class),
            $entityManager,
        );

        $service->configureWorkspace($workspace, true);

        self::assertTrue($connection->getFeatureFlags()['sharepoint_effective_access_v2']);
    }

    public function testEffectiveAccessApprovalIsIndependentAndAuditableByTheCaller(): void
    {
        [, $workspace] = $this->workspace();
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, [
            'context_api' => true,
            'sharepoint_effective_access_v2' => false,
        ]);
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');
        $service = $this->service(
            $connections,
            $this->createMock(RagAssistantBindingRepositoryInterface::class),
            $this->createMock(RagRemoteDocumentRepositoryInterface::class),
            $this->createMock(RagUsageMetricRepositoryInterface::class),
            $entityManager,
        );

        $service->approveEffectiveAccess($workspace, true);

        self::assertTrue($connection->getFeatureFlags()['sharepoint_effective_access_v2']);
        self::assertTrue($connection->isEnabled());
    }

    public function testWorkspaceStatusIsolatesAnOrphanedLocalImport(): void
    {
        [$owner, $workspace] = $this->workspace();
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn(null);
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturn(null);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('listForWorkspace')->willReturn([]);
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);
        $usage->method('sumForWorkspace')->willReturn(0);
        $provenance = $this->createMock(SharePointDocumentProvenanceRepositoryInterface::class);
        $orphan = $this->createMock(SharePointDocumentProvenanceEntity::class);
        $orphan->method('getId')->willReturn(new Id('019fa3ac-9c5a-72e5-b4f3-7e65146941d9'));
        $orphan->method('getDataUnit')->willThrowException(
            EntityNotFoundException::fromClassNameAndIdentifier('FileUnitEntity', ['id' => 'missing']),
        );
        $provenance->method('listCurrentForWorkspace')->willReturn([$orphan]);
        $service = $this->service(
            $connections,
            $assistants,
            $documents,
            $usage,
            provenance: $provenance,
        );

        $status = $service->workspaceStatus($workspace, $owner);

        self::assertSame([], $status['local_imports']);
        self::assertSame(['RAG_LOCAL_SOURCE_MISSING'], $status['integrity_warnings']);
    }

    public function testUiAndHandlersContainNoProviderSecretSurface(): void
    {
        $root = dirname(__DIR__, 3);
        $paths = [
            $root . '/resources/views/templates/admin/settings/pinecone.twig',
        ];
        $contents = '';
        foreach ($paths as $path) {
            $value = file_get_contents($path);
            self::assertIsString($value);
            $contents .= $value;
        }
        foreach (['PINECONE_API_KEY', 'pinecone.io', 'signed_url', 'assistant_name', 'data_host'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $contents);
        }
        $handlerPath = $root . '/src/Presentation/RequestHandlers/Api/Rag';
        foreach (glob($handlerPath . '/*.php') ?: [] as $path) {
            $value = file_get_contents($path);
            self::assertIsString($value);
            self::assertStringNotContainsString('ManagedRagProviderInterface', $value);
            self::assertStringNotContainsString('PineconeManagedRagProvider', $value);
        }
    }

    public function testAdminUiPresentsManagedRagCodesAsUserFacingLabels(): void
    {
        $template = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/admin/settings/pinecone.twig',
        );

        self::assertIsString($template);
        self::assertStringContainsString("missing' ? __('not configured')", $template);
        self::assertStringContainsString("not_created: __('Not created')", $template);
        self::assertStringContainsString("closed: __('Closed')", $template);
        self::assertStringContainsString('type="checkbox" class="peer sr-only"', $template);
        self::assertStringNotContainsString('type="checkbox" class="input"', $template);
        self::assertStringNotContainsString('{{ item.status }}', $template);
        self::assertStringNotContainsString('{{ item.assistant_status }}', $template);
        self::assertStringNotContainsString('{{ item.circuit }}', $template);
    }

    public function testAdminOptionsEndpointRejectsPineconeSecretFields(): void
    {
        $handlerReflection = new ReflectionClass(SaveOptionsRequestHandler::class);
        $handler = $handlerReflection->newInstanceWithoutConstructor();
        $normalizer = $handlerReflection->getMethod('normalizePineconeOptions');
        $payload = (object) ['pinecone' => ['api_key' => 'must-never-be-posted']];

        $this->expectException(UnprocessableEntityException::class);
        $normalizer->invoke($handler, $payload);
    }

    /** @return array{UserEntity,WorkspaceEntity} */
    private function workspace(): array
    {
        $owner = new UserEntity(
            new Email('control-plane@example.test'),
            new FirstName('Control'),
            new LastName('Plane'),
        );

        return [$owner, $owner->createWorkspace(new Name('Control Plane'))];
    }

    private function service(
        RagWorkspaceConnectionRepositoryInterface $connections,
        RagAssistantBindingRepositoryInterface $assistants,
        RagRemoteDocumentRepositoryInterface $documents,
        RagUsageMetricRepositoryInterface $usage,
        ?EntityManagerInterface $entityManager = null,
        ?SharePointDocumentProvenanceRepositoryInterface $provenance = null,
    ): RagControlPlaneService {
        $credentials = new class implements RagProviderCredentialProviderInterface {
            public function apiKey(): string
            {
                return 'test-only-provider-api-key';
            }
            public function keyFingerprint(): string
            {
                return 'safe-fingerprint';
            }
        };
        $access = new class implements RagDocumentAccessPolicyInterface {
            public function canRead(
                UserEntity $user,
                WorkspaceEntity $workspace,
                RagRemoteDocumentEntity $document,
            ): bool {
                return false;
            }
            public function canIngest(
                UserEntity $user,
                WorkspaceEntity $workspace,
                SharePointDocumentProvenanceEntity $provenance,
            ): bool {
                return true;
            }
        };
        /** @var ManagedRagIngestionService $ingestion */
        $ingestion = (new ReflectionClass(ManagedRagIngestionService::class))->newInstanceWithoutConstructor();
        /** @var ReingestSharePointProvenanceService $reingestion */
        $reingestion = (new ReflectionClass(
            ReingestSharePointProvenanceService::class,
        ))->newInstanceWithoutConstructor();

        return new RagControlPlaneService(
            $connections,
            $assistants,
            $documents,
            $usage,
            $credentials,
            $access,
            new OpaqueRagReferenceService(true),
            $ingestion,
            $reingestion,
            $provenance ?? $this->createMock(SharePointDocumentProvenanceRepositoryInterface::class),
            $entityManager ?? $this->createMock(EntityManagerInterface::class),
        );
    }

    private function restoreEnvironment(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
}
