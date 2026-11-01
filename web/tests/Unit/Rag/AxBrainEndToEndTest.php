<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Access\Domain\Services\AccessDecisionService;
use Ai\Application\Services\StreamPartAssembler;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuardResult;
use Ai\Application\Services\WorkspaceKnowledgeCitationScope;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Ai\Infrastructure\Services\DocumentReader\Readers\PlainTextDocumentReader;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointContentDownload;
use Microsoft\Application\Import\SharePointContentReaderInterface;
use Microsoft\Application\Import\SharePointImportPolicy;
use Microsoft\Application\Import\SharePointImportQuota;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Application\Import\SharePointMalwareScannerInterface;
use Microsoft\Application\Import\SharePointRagIngestionService;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagContextResult;
use Rag\Application\Contracts\RagContextSnippet;
use Rag\Application\Contracts\RagProviderOperation;
use Rag\Application\Contracts\WorkspaceKnowledgeResult;
use Rag\Application\Security\AvataworkRagDocumentAccessPolicy;
use Rag\Application\Security\SharePointEffectiveAccessService;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Application\Services\ManagedRagReconciliationService;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use Rag\Application\Services\WorkspaceKnowledgeRetrievalService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use ReflectionClass;
use RuntimeException;
use Tests\Support\FakeManagedRagProvider;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain from one SharePoint file to one cited chat answer, with the real
 * services wired together. Only what leaves the process is simulated:
 * Microsoft Graph (listing, download, delegated read check), the malware
 * scanner, Pinecone (FakeManagedRagProvider) and the database (mocked
 * repositories and EntityManager). Each service has its own unit tests; this
 * one catches a break in the hand-offs between them.
 */
final class AxBrainEndToEndTest extends TestCase
{
    private const ITEM_ID = 'item-retention-policy';
    private const ETAG = '"{A1B2C3D4},3"';
    private const FILE_NAME = 'Politique de conservation 2026.txt';
    // Office files open through Doc.aspx: the URL alone does not carry the
    // name, so the title can only come from the imported source name.
    private const WEB_URL = 'https://tenant.sharepoint.com/sites/team/_layouts/15/Doc.aspx?sourcedoc=%7BA1B2C3D4%7D&action=default';
    private const CONTENT = "Retention policy\nClient records are kept for ten years after the end of the engagement.\n";
    private const PASSAGE = 'Client records are kept for ten years after the end of the engagement.';

    private string|false $oldEnabled;
    private string|false $oldReferenceKey;

    /** @var array<string,mixed> the simulated world, rebuilt for each test */
    private array $world = [];

    protected function setUp(): void
    {
        $this->oldEnabled = getenv('PINECONE_GLOBAL_ENABLED');
        $this->oldReferenceKey = getenv('PINECONE_REFERENCE_KEY');
        putenv('PINECONE_GLOBAL_ENABLED=true');
        // Ingestion and retrieval must derive the same opaque references.
        putenv('PINECONE_REFERENCE_KEY=test-only-reference-key-with-32-characters');
    }

    protected function tearDown(): void
    {
        foreach (['PINECONE_GLOBAL_ENABLED' => $this->oldEnabled, 'PINECONE_REFERENCE_KEY' => $this->oldReferenceKey] as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testAnImportedSharePointFileIsCitedInTheChatAnswer(): void
    {
        $document = $this->importAndReconcile();

        $result = $this->searchAs($this->world['owner'], withPassage: true);

        self::assertSame('sources_found', $result->status);
        $citation = $result->citations[0]->jsonSerialize();
        self::assertSame('D1', $citation['id']);
        self::assertSame(self::FILE_NAME, $citation['title']);
        self::assertSame(self::WEB_URL, $citation['url']);
        self::assertSame((string) $document->getProvenance()->getId(), $citation['source_id']);
        self::assertSame(self::PASSAGE, $result->passages[0]->jsonSerialize()['content']);
        $this->world['provider']->assertExhausted();

        $guarded = $this->chat($result, 'Client records are kept for ten years [D1].');

        self::assertTrue($guarded->valid);
        self::assertFalse($guarded->replacedWithSafeAbstention);
        self::assertSame('Client records are kept for ten years [D1].', $guarded->parts->toPlainText());
        $cards = $this->sourceCards($guarded->parts);
        self::assertCount(1, $cards);
        self::assertSame(['D1', self::FILE_NAME, 'p. 2', self::WEB_URL], [
            $cards[0]->citationId, $cards[0]->title, $cards[0]->snippet, $cards[0]->url,
        ]);
    }

    public function testAMarkerTheToolNeverReturnedMakesTheChatAbstain(): void
    {
        $this->importAndReconcile();
        $result = $this->searchAs($this->world['owner'], withPassage: true);

        // The model cites a document that does not exist.
        $guarded = $this->chat($result, 'Records are kept for ten years [D2].');

        self::assertFalse($guarded->valid);
        self::assertTrue($guarded->replacedWithSafeAbstention);
        self::assertSame('UNKNOWN_CITATION_MARKER', $guarded->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $guarded->parts->toPlainText());
        self::assertSame([], $this->sourceCards($guarded->parts));
    }

    public function testAMemberMicrosoftRefusesGetsNoPassageAndTheChatAbstains(): void
    {
        $this->importAndReconcile();

        // Microsoft answers 403 for this member: the provider is never asked.
        $result = $this->searchAs($this->world['member'], withPassage: false);

        self::assertSame('abstain', $result->status);
        self::assertSame('NO_AUTHORIZED_SOURCE', $result->reason);
        self::assertSame([], $result->citations);
        self::assertSame(0, $this->world['provider']->getContextCalls());

        // Whatever the model writes from memory never reaches the reader.
        $guarded = $this->chat($result, 'Records are probably kept for five years.');

        self::assertTrue($guarded->replacedWithSafeAbstention);
        self::assertSame('NO_AUTHORIZED_SOURCE', $guarded->reason);
        self::assertSame(WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $guarded->parts->toPlainText());
        self::assertSame([], $this->sourceCards($guarded->parts));
    }

    /**
     * Stages 1 and 2: the import job downloads, scans, extracts and hands the
     * file to Pinecone; the reconciliation worker later sees the upload done.
     */
    private function importAndReconcile(): RagRemoteDocumentEntity
    {
        $this->world = $this->buildWorld();
        $w = &$this->world;

        $w['provider']->queueOperation(new RagProviderOperation('op-e2e-upsert', 'upsert_file', 'processing', 'pending'));
        $record = $w['imports']->process($w['job'], $w['serviceContext']);

        self::assertSame(SharePointImportState::SUCCEEDED, $w['job']->getState());
        self::assertSame($record, $w['provenances'][0] ?? null);
        self::assertSame(self::FILE_NAME, $record->getSourceName());
        self::assertSame(hash('sha256', self::CONTENT), $record->getContentHash());
        self::assertSame(1, $w['scans']);
        self::assertFileDoesNotExist($w['downloadPath'], 'Quarantine copy is removed after ingestion.');
        $document = $w['documents'][0] ?? null;
        self::assertInstanceOf(RagRemoteDocumentEntity::class, $document);
        self::assertSame($record, $document->getProvenance());
        // Pinecone accepted the upload but has not finished indexing it yet.
        self::assertSame(RagDocumentStatus::INDEXING, $document->getStatus());
        $upload = $w['provider']->getLastFile();
        self::assertNotNull($upload);
        self::assertSame($document->getProviderFileId(), $upload->providerFileId);

        $w['provider']->queueOperation(new RagProviderOperation('op-e2e-upsert', 'upsert_file', 'completed', $upload->providerFileId));
        self::assertSame(1, $w['reconciliation']->reconcileAll());

        self::assertSame(RagDocumentStatus::READY, $document->getStatus());
        $w['provider']->assertExhausted();

        return $document;
    }

    /** Stage 3: retrieval behind the real SharePoint access policy. */
    private function searchAs(UserEntity $user, bool $withPassage): WorkspaceKnowledgeResult
    {
        $w = $this->world;
        if ($withPassage) {
            // Pinecone returns the passage with the very metadata ingestion sent.
            $w['provider']->queueContext(new RagContextResult([new RagContextSnippet(
                self::PASSAGE, 0.91, $w['provider']->getLastFile()->providerFileId,
                $w['provider']->getLastFile()->metadata, [2],
            )], 40, 'request-e2e'));
        }

        return $w['retrieval']->search($user, $w['workspace'], 'How long are client records kept?');
    }

    /** Stage 4: one provider round of the chat, then the final citation guard. */
    private function chat(WorkspaceKnowledgeResult $result, string $answer): WorkspaceKnowledgeCitationGuardResult
    {
        // The tool serializes its result exactly like SearchWorkspaceKnowledge.
        $json = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $toolResult = (new WorkspaceKnowledgeCitationScope())->normalize(WorkspaceKnowledgeCitationGuard::TOOL, $json);

        $assembler = new StreamPartAssembler();
        $parts = $assembler->fold(new PartCollection(), new ToolResultPart('call-e2e', WorkspaceKnowledgeCitationGuard::TOOL, [], $toolResult));
        // The answer streams in pieces, as a model does.
        foreach (str_split($answer, 12) as $delta) {
            $parts = $assembler->fold($parts, new TextDeltaPart($delta));
        }
        // The persisted tool result never keeps the raw passage.
        self::assertStringNotContainsString(self::PASSAGE, (string) $parts->findToolById('call-e2e')?->result);

        return (new WorkspaceKnowledgeCitationGuard())->finalize($parts);
    }

    /** @return list<SourcePart> */
    private function sourceCards(PartCollection $parts): array
    {
        return array_values(array_filter($parts->all(), static fn (mixed $part): bool => $part instanceof SourcePart));
    }

    /** @return array<string,mixed> */
    private function buildWorld(): array
    {
        $w = ['provenances' => [], 'documents' => [], 'operations' => [], 'scans' => 0];

        // Workspace with AX Brain in its plan, one owner and one member.
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('E2E'));
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('E2E'));
        $workspace = $owner->createWorkspace(new Name('Agency'));
        $workspace->addUser($member);
        $plan = new PlanEntity(new Title('Knowledge'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['tools' => ['search_workspace_knowledge' => true]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        // Microsoft tenant, site, library and the folder bound to it.
        $tenant = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $tenant->configureGraphApplications(
            new MicrosoftClientId('22222222-2222-4222-8222-222222222222'),
            new MicrosoftClientId('33333333-3333-4333-8333-333333333333'),
            new MicrosoftClientId('44444444-4444-4444-8444-444444444444'),
        );
        $tenant->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($workspace, $tenant, 'tenant.sharepoint.com,site,web', 'https://tenant.sharepoint.com/sites/team', $urls);
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'root');
        $binding = new SharePointBindingEntity(new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $owner), $site, $drive, 'root', '/');

        // Pinecone side already provisioned for the workspace.
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, ['context_api' => true, 'sharepoint_effective_access_v2' => true]);
        $connection->markReady();
        $assistant = new RagAssistantBindingEntity($connection, 'avw-e2e-assistant', 'https://prod-1-data.ke.pinecone.io');
        $assistant->markReady();
        $provider = new FakeManagedRagProvider((string) $workspace->getId());
        $provider->expectAssistant(new RagAssistantReference('pinecone', $assistant->getAssistantName(), $assistant->getDataHost(), $assistant->getRegion(), $assistant->getStatus()->value));

        // In-memory repositories: what one service stores, the next one finds.
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work) => $work());
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);
        $connections->method('listEnabledAfter')->willReturn([$connection]);
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->method('findForWorkspace')->willReturn($assistant);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->method('add')->willReturnCallback(function (RagRemoteDocumentEntity $d): void { $this->world['documents'][] = $d; });
        $documents->method('findForWorkspaceItem')->willReturnCallback(fn () => $this->world['documents'][0] ?? null);
        $documents->method('findForProvenance')->willReturnCallback(fn () => $this->world['documents'][0] ?? null);
        $documents->method('findReadyForWorkspace')->willReturnCallback(fn () => array_values(array_filter(
            $this->world['documents'],
            static fn (RagRemoteDocumentEntity $d): bool => $d->getStatus() === RagDocumentStatus::READY,
        )));
        $operations = $this->createMock(RagRemoteOperationRepositoryInterface::class);
        $operations->method('add')->willReturnCallback(function (RagRemoteOperationEntity $o): void { $this->world['operations'][] = $o; });
        $operations->method('findForWorkspaceAndIdempotency')->willReturn(null);
        $operations->method('findDueForWorkspace')->willReturnCallback(fn () => $this->world['operations']);
        $provenances = $this->createMock(SharePointDocumentProvenanceRepositoryInterface::class);
        $provenances->method('add')->willReturnCallback(function (SharePointDocumentProvenanceEntity $p): void { $this->world['provenances'][] = $p; });
        $jobs = $this->createMock(SharePointImportJobRepositoryInterface::class);
        $references = new OpaqueRagReferenceService();
        $usage = $this->createMock(RagUsageMetricRepositoryInterface::class);

        // Graph with the import application: the file as listed, then downloaded.
        $listed = new SharePointItem(self::ITEM_ID, self::FILE_NAME, false, strlen(self::CONTENT), self::ETAG, 'ctag-3', null, self::WEB_URL, 'root', 'text/plain');
        $importGraph = $this->createMock(SharePointBrowserInterface::class);
        $importGraph->method('itemWithinRoot')->willReturn($listed);
        $download = (new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryFile('avw-e2e-sp-');
        self::assertIsString($download);
        $w['downloadPath'] = $download;
        $content = $this->createMock(SharePointContentReaderInterface::class);
        $content->method('download')->willReturnCallback(static function () use ($download): SharePointContentDownload {
            file_put_contents($download, self::CONTENT);
            return new SharePointContentDownload($download, strlen(self::CONTENT), hash('sha256', self::CONTENT), 'text/plain');
        });
        $scanner = $this->createMock(SharePointMalwareScannerInterface::class);
        $scanner->method('assertClean')->willReturnCallback(function (): void { $this->world['scans']++; });

        // The real reader, limited to plain text (its HTTP fetcher is never used).
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id) => $id === PlainTextDocumentReader::class
            ? new PlainTextDocumentReader() : throw new RuntimeException('Reader not needed: ' . $id));
        $reader = new DocumentReader((new ReflectionClass(PublicHttpFetcher::class))->newInstanceWithoutConstructor(), $container);

        $managed = new ManagedRagIngestionService($provider, $connections, $assistants, $documents, $operations, $references, $em);
        $ingestion = new SharePointRagIngestionService($scanner, new SharePointImportPolicy(), $reader, $provenances, $managed, $em);
        $w['imports'] = new SharePointImportService($importGraph, new SharePointImportPolicy(), $jobs, $provenances,
            new SharePointImportQuota($jobs), $content, $ingestion, $managed, $documents, $em);
        $w['job'] = new SharePointImportJobEntity($binding, $owner, self::ITEM_ID, self::ETAG, self::FILE_NAME, 'text/plain',
            strlen(self::CONTENT), self::WEB_URL, 'ctag-3', null, 'import-e2e:0123456789abcdef');
        $w['serviceContext'] = new GraphSecurityContext($workspace->getId(), $tenant->getId(), $tenant->getTenantId(),
            $tenant->getServiceClientId(), GraphAccessMode::SERVICE, 'test');
        $cursors = $this->createMock(RagMaintenanceCursorRepositoryInterface::class);
        $w['reconciliation'] = new ManagedRagReconciliationService($provider, $connections, $operations, $usage, $references, $em, $cursors);

        // Graph with each member's delegated token: Microsoft lets the owner
        // read the file and refuses the member.
        $ownerIdentity = new MicrosoftWorkspaceIdentityEntity($workspace, $tenant, $owner, new MicrosoftObjectId('55555555-5555-4555-8555-555555555555'), 'Owner');
        $memberIdentity = new MicrosoftWorkspaceIdentityEntity($workspace, $tenant, $member, new MicrosoftObjectId('66666666-6666-4666-8666-666666666666'), 'Member');
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturnCallback(
            static fn ($workspaceId, $tenantConnection, UserEntity $user) => $user === $owner ? $ownerIdentity : $memberIdentity,
        );
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturnCallback(
            static fn ($workspaceId, $tenantConnection, $identity, $clientId) => new DelegatedCredentialEntity($workspace, $tenantConnection, $identity, $clientId),
        );
        $delegatedGraph = $this->createMock(SharePointBrowserInterface::class);
        $delegatedGraph->method('itemWithinRoot')->willReturnCallback(
            static function (GraphSecurityContext $context) use ($memberIdentity, $listed): SharePointItem {
                if ($context->identityObjectId?->equals($memberIdentity->getObjectId())) {
                    throw new GraphClientException('GRAPH_FORBIDDEN', 'Forbidden.', 403);
                }
                return $listed;
            },
        );
        $effectiveAccess = new SharePointEffectiveAccessService($identities, $credentials,
            $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class), $delegatedGraph, $em);
        $policy = new AvataworkRagDocumentAccessPolicy(
            (new ReflectionClass(AccessDecisionService::class))->newInstanceWithoutConstructor(),
            $effectiveAccess,
        );
        $w['retrieval'] = new WorkspaceKnowledgeRetrievalService($provider, $connections, $assistants, $documents, $usage,
            $policy, $references, new WorkspaceKnowledgePolicyService($references), $em);

        $w += ['owner' => $owner, 'member' => $member, 'workspace' => $workspace, 'provider' => $provider];

        return $w;
    }
}
