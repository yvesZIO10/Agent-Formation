<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Microsoft\Application\SharePoint\SharePointSourceStatusService;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Option\Domain\Repositories\OptionRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Rag\Application\Security\SharePointEffectiveAccessService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\RagPlatformReadinessService;
use Rag\Application\Services\WorkspaceKnowledgeAvailabilityService;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use ReflectionClass;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;
use Cron\Application\Services\SchedulerHealthProbe;

final class WorkspaceKnowledgeAvailabilityServiceTest extends TestCase
{
    private string|false $oldEnabled;
    private string|false $oldApiVersion;
    private string|false $oldReferenceKey;
    private string|false $oldRegion;

    protected function setUp(): void
    {
        $this->oldEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        $this->oldApiVersion = getenv('PINECONE_API_VERSION');
        $this->oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        $this->oldRegion = getenv('PINECONE_REGION');
        putenv('PINECONE_GLOBAL_ENABLED=true');
        putenv('PINECONE_API_VERSION=2026-04');
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
        putenv('PINECONE_REGION=eu');
    }

    protected function tearDown(): void
    {
        $this->restore('PINECONE_GLOBAL_ENABLED', $this->oldEnabled);
        $this->restore('PINECONE_API_VERSION', $this->oldApiVersion);
        $this->restore('PINECONE_REFERENCE_KEY', $this->oldReferenceKey);
        $this->restore('PINECONE_REGION', $this->oldRegion);
    }

    /** @dataProvider accessScenarios */
    public function testAvailabilityReflectsEffectiveDocumentAccess(string $mode, string $expectedStatus, string $expectedReason, int $expectedCount, string $expectedStage): void
    {
        $owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('Example'),
        );
        $workspace = $owner->createWorkspace(new Name("l'Agence X"));
        $plan = new PlanEntity(new Title('Knowledge'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['tools' => ['search_workspace_knowledge' => true]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        $tenant = new MicrosoftTenantConnectionEntity(
            $workspace,
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $ssoClient = new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $delegatedClient = new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        $serviceClient = new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc');
        $tenant->configureGraphApplications($ssoClient, $delegatedClient, $serviceClient);
        $tenant->activate();
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $workspace,
            $tenant,
            $owner,
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
        $credential = new DelegatedCredentialEntity($workspace, $tenant, $identity, $delegatedClient);

        $urlPolicy = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity(
            $workspace,
            $tenant,
            'tenant.sharepoint.com,site,web',
            'https://tenant.sharepoint.com/sites/team',
            $urlPolicy,
        );
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity(
            $site,
            'drive-id',
            '7. PROCESS',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urlPolicy,
        );
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Process', $owner);
        $binding = new SharePointBindingEntity($folder, $site, $drive, 'root', '/');
        $source = new SharePointSourceScopeEntity($binding, '7. PROCESS');

        $ragConnection = new RagWorkspaceConnectionEntity($workspace);
        $ragConnection->configure(true, [
            'context_api' => true,
            'sharepoint_effective_access_v2' => $mode !== 'approval',
        ]);
        if ($mode !== 'approval') {
            $ragConnection->markReady();
        }
        $assistant = new \Rag\Domain\Entities\RagAssistantBindingEntity($ragConnection, 'avw-availability', 'https://prod-1-data.ke.pinecone.io');
        $assistant->markReady();
        $provenance = new \Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity(
            $binding, null, $owner, 'item-1', 'https://tenant.sharepoint.com/sites/team/Documents/report.txt',
            'etag-1', 'ctag-1', hash('sha256', 'Content'), 7, 'text/plain', null,
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 1,
        );
        $document = new \Rag\Domain\Entities\RagRemoteDocumentEntity($assistant, $provenance, 'avw_file_1', $tenant->getTenantId()->value, $site->getSiteId(), $drive->getDriveId(), \Rag\Domain\ValueObjects\RagClassification::INTERNAL);
        $document->markReady();
        $readyDocuments = $mode === 'approval' ? [] : ($mode === 'capacity' ? array_fill(0, 1001, $document) : [$document]);
        $options = $this->createMock(OptionRepositoryInterface::class);
        $options->method('ofKey')->willReturn(new \Option\Domain\Entities\OptionEntity(
            new \Option\Domain\ValueObjects\Key('cron'), new \Option\Domain\ValueObjects\Value(json_encode(['last_run' => time()], JSON_THROW_ON_ERROR)),
        ));
        $scheduler = new SchedulerHealthProbe($options);
        $ragConnections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $ragConnections->method('findForWorkspace')->willReturn($ragConnection);
        $platform = new RagPlatformReadinessService(
            new class implements RagProviderCredentialProviderInterface {
                public function apiKey(): string { return 'test-key'; }
                public function keyFingerprint(): string { return 'fingerprint'; }
            },
            new OpaqueRagReferenceService(true),
            $ragConnections,
        );
        $jobs = $this->createMock(SharePointImportJobRepositoryInterface::class);
        $jobs->method('listForBinding')->willReturn([]);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('listForBinding')->willReturn($readyDocuments);
        $documents->method('findReadyForWorkspace')->willReturn($readyDocuments);
        $sourceStatus = new SharePointSourceStatusService(
            $jobs,
            $documents,
            $scheduler,
            $platform,
        );
        $microsoftConnections = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $microsoftConnections->method('listForWorkspace')->willReturn([$tenant]);
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);
        $sources = $this->createMock(SharePointSourceScopeRepositoryInterface::class);
        $sources->method('listForWorkspace')->willReturn([$source]);
        $decisions = $this->createMock(\Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface::class);
        $decision = $mode === 'pending' ? null : new \Rag\Domain\Entities\SharePointDocumentUserAccessEntity(
            $workspace, $document, $owner,
            match ($mode) { 'allow' => \Rag\Domain\ValueObjects\SharePointAccessDecision::ALLOW, 'unknown' => \Rag\Domain\ValueObjects\SharePointAccessDecision::UNKNOWN, default => \Rag\Domain\ValueObjects\SharePointAccessDecision::DENY },
            'GRAPH_READ_CONFIRMED',
        );
        $decisions->method('find')->willReturn($decision);
        $decisions->method('findForDocuments')->willReturn($decision === null ? [] : [$decision]);
        $effectiveAccess = new SharePointEffectiveAccessService(
            $identities, $credentials, $decisions,
            $this->createMock(\Microsoft\Application\SharePoint\SharePointBrowserInterface::class),
            $this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
        );
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturn($assistant);
        $service = new WorkspaceKnowledgeAvailabilityService(
            $ragConnections,
            $assistants,
            $documents,
            $microsoftConnections,
            $identities,
            $credentials,
            $sources,
            $sourceStatus,
            $platform,
            $scheduler,
            $effectiveAccess,
            new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService(true)),
        );

        $status = $service->status($owner, $workspace);

        self::assertSame($expectedStatus, $status['status']);
        self::assertSame($expectedReason, $status['reason']);
        self::assertSame(1, $status['source_count']);
        self::assertSame($expectedCount, $status['ready_document_count']);
        self::assertSame('ready', $status['stages']['microsoft']);
        self::assertSame($expectedStage, $status['stages']['documents']);
        self::assertSame(match ($mode) { 'allow' => 'ready', 'deny' => 'denied', default => 'checking' }, $status['stages']['user_access']);
    }

    public static function accessScenarios(): array
    {
        return [
            ['approval', 'action_required', 'SHAREPOINT_EFFECTIVE_ACCESS_APPROVAL_REQUIRED', 0, 'selected'],
            ['deny', 'action_required', 'KNOWLEDGE_SOURCE_ACCESS_REQUIRED', 0, 'none'],
            ['pending', 'preparing', 'SHAREPOINT_ACCESS_CHECK_IN_PROGRESS', 0, 'preparing'],
            ['allow', 'ready', 'KNOWLEDGE_READY', 1, 'ready'],
            ['unknown', 'preparing', 'SHAREPOINT_ACCESS_CHECK_IN_PROGRESS', 0, 'preparing'],
            ['capacity', 'action_required', 'KNOWLEDGE_CORPUS_LIMIT_EXCEEDED', 0, 'ready'],
        ];
    }

    public function testOutsiderGetsNoCountsAndTriggersNoRepositoryReads(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('Test'));
        $outsider = new UserEntity(new Email('outsider@example.test'), new FirstName('Other'), new LastName('Test'));
        $workspace = $owner->createWorkspace(new Name('Private workspace'));
        $service = (new ReflectionClass(WorkspaceKnowledgeAvailabilityService::class))->newInstanceWithoutConstructor();
        $status = $service->status($outsider, $workspace);
        self::assertSame('forbidden', $status['status']);
        self::assertSame('', $status['workspace_name']);
        self::assertSame(0, $status['source_count']);
        self::assertSame(0, $status['ready_document_count']);
    }

    private function restore(string $name, string|false $value): void
    {
        $value === false ? putenv($name) : putenv($name . '=' . $value);
    }
}
