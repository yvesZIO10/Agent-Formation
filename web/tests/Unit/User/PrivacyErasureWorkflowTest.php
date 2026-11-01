<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Ai\Domain\Embedding\VectorStoreInterface;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use User\Application\Privacy\PrivacyErasureStatus;
use User\Application\Privacy\PrivacyErasureStep;
use User\Application\Privacy\PrivacyErasureOrchestrator;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use User\Infrastructure\Privacy\PrivacyAssetPlan;
use User\Infrastructure\Privacy\PrivacyAssetRevalidator;
use User\Infrastructure\Privacy\PrivacyDatabaseEraser;
use User\Infrastructure\Privacy\PrivacyDataExporter;
use User\Infrastructure\Privacy\PrivacyErasureAssetStore;
use User\Infrastructure\Privacy\PrivacyErasureExecutor;
use User\Infrastructure\Privacy\PrivacyErasureStore;
use User\Infrastructure\Privacy\PrivacyGovernance;
use User\Infrastructure\Privacy\PrivacyInventoryService;
use User\Infrastructure\Privacy\PrivacyLegalHoldService;
use User\Infrastructure\Privacy\PrivacyStorageEraser;
use User\Infrastructure\Privacy\PrivacySubscriptionCanceller;
use User\Infrastructure\Privacy\PrivacySubjectHasher;

final class PrivacyErasureWorkflowTest extends TestCase
{
    private Connection $connection;
    private EntityManagerInterface $em;
    private UserEntity $user;
    private string $userId;
    private string $ownedWorkspaceId;
    private string $sharedWorkspaceId;
    private string $exclusiveFileId;
    private string $sharedFileId;
    private PrivacySubjectHasher $hasher;
    private PrivacyGovernance $governance;
    private PrivacyInventoryService $inventory;
    private PrivacyAssetRevalidator $revalidator;
    private PrivacyErasureAssetStore $assets;
    private PrivacyErasureStore $store;
    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->createSchema();

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getConnection')->willReturn($this->connection);
        $this->hasher = new PrivacySubjectHasher('privacy-test-key');
        $this->governance = new PrivacyGovernance(
            $this->em,
            'retention-v1',
        );
        $this->inventory = new PrivacyInventoryService(
            $this->em,
            $this->governance,
            $this->hasher
        );
        $this->revalidator = new PrivacyAssetRevalidator(
            $this->connection,
            $this->inventory,
        );
        $this->store = new PrivacyErasureStore($this->connection);
        $this->assets = new PrivacyErasureAssetStore($this->connection);

        $this->seedFixture();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testDryRunInventoryDoesNotWriteAndHoldBlocksExecution(): void
    {
        $preview = $this->inventory->preview($this->user);

        self::assertSame(1, $preview->categories['owned_workspaces']);
        self::assertSame(2, $preview->categories['private_library_items']);
        self::assertSame(1, $preview->categories['shared_library_items_retained']);
        self::assertSame(1, $preview->categories['files_to_delete']);
        self::assertSame(1, $preview->categories['files_retained_as_shared']);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM privacy_erasure_request'
            )
        );

        $digest = $this->hasher->forUser($this->user);
        $this->connection->insert('privacy_legal_hold', [
            'id' => Uuid::uuid4()->getBytes(),
            'subject_digest' => $digest,
            'reason_code' => 'litigation',
            'policy_version' => 'retention-v1',
            'is_active' => 1,
            'decided_at' => '2026-07-15 12:00:00',
        ], ['id' => ParameterType::BINARY]);

        $decision = $this->governance->decision($digest);
        self::assertTrue($decision->legalHold);
        self::assertFalse($decision->allowed);

        $unconfigured = new PrivacyGovernance($this->em);
        self::assertFalse($unconfigured->decision($digest)->allowed);
    }

    public function testImmediateModeDoesNotRequireExternalAttestation(): void
    {
        $governance = new PrivacyGovernance($this->em);

        self::assertTrue($governance->executionIsConfigured());
        self::assertTrue($governance->decision('unheld-test-subject')->allowed);
    }

    public function testRequestIsIdempotentResumableAndReceiptHasNoPii(): void
    {
        $digest = $this->hasher->forUser($this->user);
        $preview = $this->inventory->preview($this->user);
        $assets = $this->inventory->assets($this->user);
        $decision = $this->governance->decision($digest);

        $first = $this->store->createOrLoad(
            $this->user,
            $digest,
            $preview,
            $assets,
            $decision
        );
        $second = $this->store->createOrLoad(
            $this->user,
            $digest,
            $preview,
            $assets,
            $decision
        );

        self::assertSame($first->receiptId, $second->receiptId);
        self::assertSame(PrivacyErasureStatus::QUEUED, $first->status);
        $receiptJson = json_encode($first, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('person@example.test', $receiptJson);
        self::assertStringNotContainsString('Privacy', $receiptJson);
        self::assertStringNotContainsString(
            $this->user->getId()->getValue()->toString(),
            $receiptJson
        );
        self::assertSame(
            count(PrivacyErasureStep::ordered()),
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM privacy_erasure_outbox'
            )
        );

        $step = $this->store->steps()->claimNextStep($first->receiptId);
        self::assertSame(PrivacyErasureStep::GOVERNANCE, $step);
        $this->store->steps()->failStep(
            $first->receiptId,
            PrivacyErasureStep::GOVERNANCE,
            'synthetic_failure'
        );
        self::assertSame(
            PrivacyErasureStatus::FAILED,
            $this->store->receiptById($first->receiptId)->status
        );
        self::assertNotContains(
            $first->receiptId,
            $this->store->steps()->runnableRequestIds(10)
        );

        $this->connection->executeStatement(
            "UPDATE privacy_erasure_outbox SET available_at = '2000-01-01 00:00:00'"
            . " WHERE step = 'governance'"
        );
        $this->store->steps()->applyGovernance($first->receiptId, $decision);
        self::assertSame(
            PrivacyErasureStatus::FAILED,
            $this->store->receiptById($first->receiptId)->status
        );
        self::assertContains(
            $first->receiptId,
            $this->store->steps()->runnableRequestIds(10)
        );
        self::assertSame(
            PrivacyErasureStep::GOVERNANCE,
            $this->store->steps()->claimNextStep($first->receiptId)
        );
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                "SELECT attempts FROM privacy_erasure_outbox"
                . " WHERE step = 'governance'"
            )
        );
    }

    public function testRequestWritesOnlyPseudonymizedSecurityAuditData(): void
    {
        $audit = $this->securityAudit();
        $this->connection->executeStatement('DELETE FROM subscription');
        $executor = $this->executor(
            $this->createMock(VectorStoreInterface::class)
        );
        $orchestrator = new PrivacyErasureOrchestrator(
            $this->inventory,
            $this->hasher,
            $this->governance,
            $this->store,
            $executor,
            $audit,
        );

        $receipt = $orchestrator->request($this->user);
        self::assertSame(PrivacyErasureStatus::COMPLETED, $receipt->status);
        $row = $this->connection->fetchAssociative(
            'SELECT event_type, actor_ref, subject_ref, metadata'
            . ' FROM security_audit_log'
        );

        self::assertNotFalse($row);
        self::assertSame('privacy.erasure', $row['event_type']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $row['actor_ref']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $row['subject_ref']);
        $persisted = json_encode($row, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('person@example.test', $persisted);
        self::assertStringNotContainsString((string) $this->user->getId(), $persisted);
        self::assertStringNotContainsString($receipt->receiptId, $persisted);
    }

    public function testAuditOutageNeverReplaysCompletedDestructiveStep(): void
    {
        $digest = $this->hasher->forUser($this->user);
        $embeddingId = Uuid::fromBytes($this->exclusiveFileId)->toString();
        $receipt = $this->store->createOrLoad(
            $this->user,
            $digest,
            $this->inventory->preview($this->user),
            new PrivacyAssetPlan([], [$embeddingId], 0),
            $this->governance->decision($digest)
        );
        $this->connection->executeStatement(
            "UPDATE privacy_erasure_outbox SET status = 'completed',"
            . " completed_at = '2026-07-15 12:00:00', error_code = NULL"
            . " WHERE step IN ('governance', 'cancel_subscriptions')"
        );
        $vectors = $this->createMock(VectorStoreInterface::class);
        $vectors->expects(self::once())
            ->method('remove')
            ->with(self::callback(
                static fn(object $id): bool => (string) $id === $embeddingId
            ));
        $executor = $this->executor($vectors);
        $failingAudit = new SecurityAuditTrail(
            $this->connection,
            '0123456789abcdef0123456789abcdef01234567',
            [],
            1,
        );
        $orchestrator = new PrivacyErasureOrchestrator(
            $this->inventory,
            $this->hasher,
            $this->governance,
            $this->store,
            $executor,
            $failingAudit,
        );

        $orchestrator->process($receipt->receiptId);
        self::assertSame(
            'completed',
            $this->connection->fetchOne(
                "SELECT status FROM privacy_erasure_outbox"
                . " WHERE step = 'delete_embeddings'"
            )
        );
        self::assertSame(
            'audit_pending',
            $this->connection->fetchOne(
                "SELECT error_code FROM privacy_erasure_outbox"
                . " WHERE step = 'delete_embeddings'"
            )
        );

        $orchestrator->process($receipt->receiptId);
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT attempts FROM privacy_erasure_outbox"
                . " WHERE step = 'delete_embeddings'"
            )
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT attempts FROM privacy_erasure_outbox"
                . " WHERE step = 'delete_files'"
            )
        );

        $this->connection->insert('privacy_legal_hold', [
            'id' => Uuid::uuid4()->getBytes(),
            'subject_digest' => $digest,
            'reason_code' => 'audit-recovery',
            'policy_version' => 'retention-v1',
            'is_active' => true,
            'decided_at' => '2026-07-15 12:00:00',
        ], ['id' => ParameterType::BINARY]);
        $recovery = new PrivacyErasureOrchestrator(
            $this->inventory,
            $this->hasher,
            $this->governance,
            $this->store,
            $executor,
            $this->securityAudit(),
        );
        $recovery->process($receipt->receiptId);

        self::assertNull($this->connection->fetchOne(
            "SELECT error_code FROM privacy_erasure_outbox"
            . " WHERE step = 'delete_embeddings'"
        ));
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT attempts FROM privacy_erasure_outbox"
                . " WHERE step = 'delete_files'"
            )
        );
        self::assertSame(
            PrivacyErasureStatus::HELD,
            $this->store->receiptById($receipt->receiptId)->status
        );
    }

    public function testLegalHoldAdministrationIsIdempotentAndAudited(): void
    {
        $audit = $this->securityAudit();
        $actor = new UserEntity(
            new Email('privacy-admin@example.test'),
            new FirstName('Privacy'),
            new LastName('Admin')
        );
        $actor->setRole(Role::ADMIN);
        $holds = new PrivacyLegalHoldService(
            $this->connection,
            $this->hasher,
            $audit,
        );

        self::assertTrue($holds->apply(
            $this->user,
            $actor,
            'litigation',
            'retention-v1',
        ));
        self::assertFalse($holds->apply(
            $this->user,
            $actor,
            'litigation',
            'retention-v1',
        ));
        self::assertTrue(
            $this->governance
                ->decision($this->hasher->forUser($this->user))
                ->legalHold
        );
        self::assertTrue($holds->release($this->user, $actor));
        self::assertFalse($holds->release($this->user, $actor));
        self::assertTrue(
            $this->governance
                ->decision($this->hasher->forUser($this->user))
                ->allowed
        );
        self::assertSame(2, $audit->verify());

        $rows = $this->connection->fetchAllAssociative(
            'SELECT event_type, outcome, actor_ref, subject_ref, metadata'
            . ' FROM security_audit_log ORDER BY sequence_id'
        );
        self::assertSame('privacy.legal_hold', $rows[0]['event_type']);
        self::assertSame('applied', $rows[0]['outcome']);
        self::assertSame('released', $rows[1]['outcome']);
        $persisted = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString((string) $this->user->getId(), $persisted);
        self::assertStringNotContainsString((string) $actor->getId(), $persisted);
        self::assertStringNotContainsString('privacy-admin@example.test', $persisted);
    }

    public function testLegalHoldSerializesWithRunningErasureStep(): void
    {
        $receipt = $this->store->createOrLoad(
            $this->user,
            $this->hasher->forUser($this->user),
            $this->inventory->preview($this->user),
            $this->inventory->assets($this->user),
            $this->governance->decision($this->hasher->forUser($this->user))
        );
        self::assertSame(
            PrivacyErasureStep::GOVERNANCE,
            $this->store->steps()->claimNextStep($receipt->receiptId)
        );

        $actor = new UserEntity(
            new Email('hold-admin@example.test'),
            new FirstName('Hold'),
            new LastName('Admin')
        );
        $actor->setRole(Role::ADMIN);
        $holds = new PrivacyLegalHoldService(
            $this->connection,
            $this->hasher,
            $this->securityAudit(),
        );

        try {
            $holds->apply(
                $this->user,
                $actor,
                'litigation',
                'retention-v1',
            );
            self::fail('A hold was committed while erasure owned the subject.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString(
                'while an erasure step is running',
                $error->getMessage()
            );
        }
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM privacy_legal_hold'
            )
        );

        $this->store->steps()->failStep(
            $receipt->receiptId,
            PrivacyErasureStep::GOVERNANCE,
            'worker_stopped_for_hold'
        );
        self::assertTrue($holds->apply(
            $this->user,
            $actor,
            'litigation',
            'retention-v1',
        ));
        self::assertNull(
            $this->store->steps()->claimNextStep($receipt->receiptId)
        );
        self::assertSame(
            PrivacyErasureStatus::HELD,
            $this->store->receiptById($receipt->receiptId)->status
        );
    }

    public function testStoragePrecedesDatabaseAndSharedContentIsRetained(): void
    {
        $plan = new PrivacyAssetPlan(
            [[
                'id' => Uuid::fromBytes($this->exclusiveFileId)->toString(),
                'storage' => 'local',
                'object_key' => 'users/private-output.png',
            ]],
            [Uuid::fromBytes($this->exclusiveFileId)->toString()],
            1
        );
        $receipt = $this->store->createOrLoad(
            $this->user,
            $this->hasher->forUser($this->user),
            $this->inventory->preview($this->user),
            $plan,
            $this->governance->decision($this->hasher->forUser($this->user))
        );
        $database = new PrivacyDatabaseEraser($this->em, $this->assets);

        try {
            $database->deletePrivateData($receipt->receiptId, $this->userId);
            self::fail('Database erasure ran before storage erasure.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('cannot precede', $error->getMessage());
        }

        $vectors = $this->createMock(VectorStoreInterface::class);
        $vectors->expects(self::once())->method('remove');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->expects(self::once())
            ->method('fileExists')
            ->with('users/private-output.png')
            ->willReturn(true);
        $cdn->expects(self::once())
            ->method('delete')
            ->with('users/private-output.png');
        $private = $this->createMock(PrivateStorageInterface::class);
        $private->expects(self::never())->method('delete');
        $storage = new PrivacyStorageEraser(
            $this->store,
            $this->assets,
            $this->revalidator,
            $vectors,
            $cdn,
            $private
        );

        $storage->deleteEmbeddings($receipt->receiptId);
        $storage->deleteFiles($receipt->receiptId);
        $deleted = $database->deletePrivateData(
            $receipt->receiptId,
            $this->userId
        );
        self::assertGreaterThan(0, array_sum($deleted));
        foreach ([
            'microsoft_workspace_identity',
            'microsoft_delegated_credential',
            'microsoft_token_secret',
            'microsoft_identity_migration_issue',
            'workspace_membership',
            'sharepoint_document_user_access',
        ] as $deletedPersonalTable) {
            self::assertSame(
                0,
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM ' . $deletedPersonalTable,
                ),
                $deletedPersonalTable . ' must not retain a deleted user.',
            );
        }
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM microsoft_tenant_connection',
            ),
            'The workspace-level Microsoft configuration must be retained.',
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM library_item WHERE workspace_id = ?',
                [$this->ownedWorkspaceId],
                [ParameterType::BINARY]
            )
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM library_item WHERE workspace_id = ?',
                [$this->sharedWorkspaceId],
                [ParameterType::BINARY]
            )
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM file WHERE id = ?',
                [$this->exclusiveFileId],
                [ParameterType::BINARY]
            )
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM file WHERE id = ?',
                [$this->sharedFileId],
                [ParameterType::BINARY]
            )
        );

        $anonymized = $database->anonymizeSubject(
            $receipt->receiptId,
            $this->userId
        );
        self::assertSame(1, $anonymized['subjects_anonymized']);
        $user = $this->connection->fetchAssociative(
            'SELECT email, first_name, last_name, status, erased_at'
            . ' FROM user WHERE id = ?',
            [$this->userId],
            [ParameterType::BINARY]
        );
        self::assertNotFalse($user);
        self::assertStringNotContainsString('person@example.test', $user['email']);
        self::assertSame('Erased', $user['first_name']);
        self::assertSame('User', $user['last_name']);
        self::assertSame(0, (int) $user['status']);
        self::assertNotNull($user['erased_at']);
        self::assertNull($this->connection->fetchOne(
            'SELECT openai_api_key FROM workspace WHERE id = ?',
            [$this->ownedWorkspaceId],
            [ParameterType::BINARY]
        ));
        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM "order"')
        );

        // Re-running completed database operations is safe.
        $database->deletePrivateData($receipt->receiptId, $this->userId);
        $database->anonymizeSubject($receipt->receiptId, $this->userId);
        $this->store->finalize($receipt->receiptId);
        $final = $this->store->receiptById($receipt->receiptId);
        self::assertSame(PrivacyErasureStatus::COMPLETED, $final->status);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM privacy_erasure_asset'
            )
        );
    }

    public function testPartialFileFailureCanResumeWithoutDoubleDelete(): void
    {
        $plan = new PrivacyAssetPlan(
            [[
                'id' => Uuid::fromBytes($this->exclusiveFileId)->toString(),
                'storage' => 'local',
                'object_key' => 'users/private-output.png',
            ]],
            [],
            0
        );
        $digest = $this->hasher->forUser($this->user);
        $receipt = $this->store->createOrLoad(
            $this->user,
            $digest,
            $this->inventory->preview($this->user),
            $plan,
            $this->governance->decision($digest)
        );
        $vectors = $this->createMock(VectorStoreInterface::class);
        $private = $this->createMock(PrivateStorageInterface::class);
        $failingCdn = $this->createMock(CdnInterface::class);
        $failingCdn->method('getAdapterLookupKey')->willReturn('local');
        $failingCdn->method('fileExists')->willReturn(true);
        $failingCdn->method('delete')->willThrowException(
            new RuntimeException('synthetic storage outage')
        );

        try {
            (new PrivacyStorageEraser(
                $this->store,
                $this->assets,
                $this->revalidator,
                $vectors,
                $failingCdn,
                $private
            ))->deleteFiles($receipt->receiptId);
            self::fail('Synthetic storage outage was ignored.');
        } catch (RuntimeException $error) {
            self::assertSame('synthetic storage outage', $error->getMessage());
        }
        self::assertSame(1, $this->assets->pendingCount($receipt->receiptId));

        $healthyCdn = $this->createMock(CdnInterface::class);
        $healthyCdn->method('getAdapterLookupKey')->willReturn('local');
        $healthyCdn->method('fileExists')->willReturn(false);
        $healthyCdn->expects(self::never())->method('delete');
        self::assertSame(
            1,
            (new PrivacyStorageEraser(
                $this->store,
                $this->assets,
                $this->revalidator,
                $vectors,
                $healthyCdn,
                $private
            ))->deleteFiles($receipt->receiptId)
        );
        self::assertSame(0, $this->assets->pendingCount($receipt->receiptId));
    }

    public function testAssetsReclassifiedAsSharedAreNotDestroyed(): void
    {
        $dataUnitId = Uuid::uuid4()->getBytes();
        $this->connection->insert('data_unit', [
            'id' => $dataUnitId,
            'workspace_id' => $this->sharedWorkspaceId,
            'user_id' => $this->userId,
            'visibility' => 0,
            'file_id' => null,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);
        $fileTarget = Uuid::fromBytes($this->exclusiveFileId)->toString();
        $dataUnitTarget = Uuid::fromBytes($dataUnitId)->toString();
        $plan = new PrivacyAssetPlan(
            [[
                'id' => $fileTarget,
                'storage' => 'local',
                'object_key' => 'users/private-output.png',
            ]],
            [$fileTarget, $dataUnitTarget],
            0
        );
        $receipt = $this->store->createOrLoad(
            $this->user,
            $this->hasher->forUser($this->user),
            $this->inventory->preview($this->user),
            $plan,
            $this->governance->decision($this->hasher->forUser($this->user))
        );

        $otherUserId = $this->connection->fetchOne(
            'SELECT id FROM user WHERE email = ?',
            ['other@example.test']
        );
        self::assertIsString($otherUserId);
        $this->insertLibraryItem(
            Uuid::uuid4()->getBytes(),
            $this->sharedWorkspaceId,
            $otherUserId,
            1,
            'New shared reference',
            $this->exclusiveFileId
        );
        $this->connection->update(
            'data_unit',
            ['visibility' => 1],
            ['id' => $dataUnitId],
            ['id' => ParameterType::BINARY]
        );

        $vectors = $this->createMock(VectorStoreInterface::class);
        $vectors->expects(self::never())->method('remove');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('fileExists');
        $cdn->expects(self::never())->method('delete');
        $private = $this->createMock(PrivateStorageInterface::class);
        $private->expects(self::never())->method('delete');
        $storage = new PrivacyStorageEraser(
            $this->store,
            $this->assets,
            $this->revalidator,
            $vectors,
            $cdn,
            $private,
        );

        self::assertSame(0, $storage->deleteEmbeddings($receipt->receiptId));
        self::assertSame(0, $storage->deleteFiles($receipt->receiptId));
        self::assertSame(0, $this->assets->pendingCount($receipt->receiptId));
        self::assertSame(
            [],
            $this->assets->completedFileTargetIds($receipt->receiptId)
        );
        self::assertSame(
            3,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM privacy_erasure_asset"
                . " WHERE status = 'retained_shared'"
            )
        );
        $counters = $this->store->receiptById($receipt->receiptId)->counters;
        self::assertSame(1, $counters['files_reclassified_as_shared']);
        self::assertSame(2, $counters['embeddings_reclassified_as_shared']);
    }

    public function testExportIsTenantScopedAndExcludesSecrets(): void
    {
        $otherUserId = $this->connection->fetchOne(
            'SELECT id FROM user WHERE email = ?',
            ['other@example.test']
        );
        self::assertIsString($otherUserId);
        $this->connection->insert('library_item', [
            'id' => Uuid::uuid4()->getBytes(),
            'workspace_id' => $this->sharedWorkspaceId,
            'user_id' => $otherUserId,
            'visibility' => 1,
            'title' => 'Other tenant record',
            'content' => 'other tenant secret',
            'model' => 'test-model',
            'state' => 1,
            'discr' => 'document',
            'request_params' => '{}',
            'created_at' => '2026-07-15 12:00:00',
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);

        $stream = new Stream('php://temp/maxmemory:1024', 'w+b');
        (new PrivacyDataExporter($this->em))->writeJson($this->user, $stream);
        $stream->rewind();
        $json = $stream->getContents();
        $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('avatawork-portability-v1', $export['format']);
        self::assertCount(1, $export['data']['profile']);
        self::assertCount(1, $export['data']['owned_workspaces']);
        self::assertCount(3, $export['data']['library_items']);
        self::assertStringNotContainsString('other@example.test', $json);
        self::assertStringNotContainsString('other tenant secret', $json);
        self::assertStringNotContainsString('plaintext-must-disappear', $json);
        self::assertStringNotContainsString('https://secret.invalid', $json);
        self::assertStringNotContainsString('openai_api_key', $json);
        foreach ($export['manifest']['categories'] as $category) {
            self::assertMatchesRegularExpression(
                '/\A[0-9a-f]{64}\z/',
                $category['sha256']
            );
        }
    }

    public function testExportHoldsEveryDeclaredCategoryAndAManifestThatMatchesIt(): void
    {
        $export = $this->export($this->user);
        $declared = array_keys(
            (new ReflectionClass(PrivacyDataExporter::class))->getConstant('CATEGORIES')
        );

        // US-109: nothing declared is left out, nothing undeclared comes in.
        self::assertSame($declared, array_keys($export['data']));
        self::assertSame($declared, array_column($export['manifest']['categories'], 'category'));
        self::assertGreaterThanOrEqual(25, count($declared));

        foreach ($export['manifest']['categories'] as $category) {
            self::assertCount(
                $category['records'],
                $export['data'][$category['category']],
                $category['category']
            );
        }
        self::assertContains('other_users_and_tenants', $export['manifest']['excluded_by_design']);
        self::assertContains('password_and_session_material', $export['manifest']['excluded_by_design']);
        self::assertContains('api_and_byok_secrets', $export['manifest']['excluded_by_design']);
    }

    public function testExportIsTheSameWhenAskedTwice(): void
    {
        $first = $this->export($this->user);
        $second = $this->export($this->user);

        self::assertSame($first['data'], $second['data']);
        self::assertSame($first['manifest']['categories'], $second['manifest']['categories']);
    }

    public function testExportHoldsTheProfileOfTheSubjectWithoutCredentials(): void
    {
        $export = $this->export($this->user);
        $profile = $export['data']['profile'][0];

        self::assertSame('person@example.test', $profile['email']);
        foreach (array_keys($profile) as $column) {
            self::assertDoesNotMatchRegularExpression(
                '/password|token|secret|api_key|session|recovery/i',
                (string) $column
            );
        }
    }

    public function testExportOfAnotherAccountHoldsNothingOfTheSubject(): void
    {
        $otherUserId = $this->connection->fetchOne(
            'SELECT id FROM user WHERE email = ?',
            ['other@example.test']
        );
        self::assertIsString($otherUserId);
        $other = $this->createStub(UserEntity::class);
        $other->method('getId')->willReturn(
            new \Shared\Domain\ValueObjects\Id(Uuid::fromBytes($otherUserId)->toString())
        );

        $stream = new Stream('php://temp/maxmemory:1024', 'w+b');
        (new PrivacyDataExporter($this->em))->writeJson($other, $stream);
        $stream->rewind();
        $json = $stream->getContents();
        $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $export['data']['profile']);
        self::assertSame('other@example.test', $export['data']['profile'][0]['email']);
        self::assertStringNotContainsString('person@example.test', $json);
        // The subject's own workspace and what it holds stay out of reach.
        foreach ($export['data']['owned_workspaces'] as $workspace) {
            self::assertNotSame('Personal', $workspace['name'] ?? null);
        }
    }

    public function testExportEndpointServesOnlyTheCallerAsAPrivateDownload(): void
    {
        $audit = $this->securityAudit();
        $handler = new \Presentation\RequestHandlers\Api\Account\ExportAccountDataRequestHandler(
            new PrivacyDataExporter($this->em),
            $audit,
        );

        $response = $handler->handle(
            (new \Laminas\Diactoros\ServerRequest())->withAttribute(UserEntity::class, $this->user)
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertStringStartsWith('attachment;', $response->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString('person@example.test', $body);
        self::assertStringNotContainsString('other@example.test', $body);
        self::assertStringNotContainsString('other tenant', strtolower($body));

        // The audit trail keeps counts and pseudonyms, never the export.
        $row = $this->connection->fetchAssociative(
            'SELECT event_type, actor_ref, subject_ref, metadata FROM security_audit_log'
        );
        self::assertNotFalse($row);
        self::assertSame('privacy.export', $row['event_type']);
        self::assertSame(
            ['category_count', 'record_count'],
            array_keys(json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR))
        );
        $persisted = json_encode($row, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('person@example.test', $persisted);
        self::assertStringNotContainsString((string) $this->user->getId(), $persisted);
    }

    /** @return array<string, mixed> */
    private function export(UserEntity $user): array
    {
        $stream = new Stream('php://temp/maxmemory:1024', 'w+b');
        (new PrivacyDataExporter($this->em))->writeJson($user, $stream);
        $stream->rewind();

        return json_decode($stream->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function seedFixture(): void
    {
        $this->user = new UserEntity(
            new Email('person@example.test'),
            new FirstName('Privacy'),
            new LastName('Subject')
        );
        $this->userId = $this->user->getId()->getValue()->getBytes();
        $this->ownedWorkspaceId = $this->user
            ->getCurrentWorkspace()
            ->getId()
            ->getValue()
            ->getBytes();
        $otherUserId = Uuid::uuid4()->getBytes();
        $this->sharedWorkspaceId = Uuid::uuid4()->getBytes();
        $this->exclusiveFileId = Uuid::uuid4()->getBytes();
        $this->sharedFileId = Uuid::uuid4()->getBytes();

        $this->insertUser(
            $this->userId,
            'person@example.test',
            'Privacy',
            'Subject'
        );
        $this->insertUser(
            $otherUserId,
            'other@example.test',
            'Other',
            'Tenant'
        );
        $this->insertWorkspace(
            $this->ownedWorkspaceId,
            $this->userId,
            'Personal',
            'plaintext-must-disappear'
        );
        $this->insertWorkspace(
            $this->sharedWorkspaceId,
            $otherUserId,
            'Other tenant',
            null
        );
        $this->connection->insert('workspace_user', [
            'workspace_id' => $this->sharedWorkspaceId,
            'user_id' => $this->userId,
        ], [
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);

        $this->insertFile(
            $this->exclusiveFileId,
            'users/private-output.png'
        );
        $this->insertFile($this->sharedFileId, 'shared/shared-output.png');
        $this->insertLibraryItem(
            Uuid::uuid4()->getBytes(),
            $this->ownedWorkspaceId,
            $this->userId,
            0,
            'Private exclusive',
            $this->exclusiveFileId
        );
        $this->insertLibraryItem(
            Uuid::uuid4()->getBytes(),
            $this->ownedWorkspaceId,
            $this->userId,
            0,
            'Private with shared file',
            $this->sharedFileId
        );
        $this->insertLibraryItem(
            Uuid::uuid4()->getBytes(),
            $this->sharedWorkspaceId,
            $this->userId,
            1,
            'Shared authorship',
            $this->sharedFileId
        );
        $this->connection->insert('work_folder_context_block', [
            'id' => Uuid::uuid4()->getBytes(),
            'workspace_id' => $this->ownedWorkspaceId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('subscription', [
            'id' => Uuid::uuid4()->getBytes(),
            'workspace_id' => $this->ownedWorkspaceId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
        ]);
        $this->connection->executeStatement(
            'INSERT INTO "order" (id, workspace_id, status, currency_code,'
            . ' created_at) VALUES (?, ?, ?, ?, ?)',
            [
                Uuid::uuid4()->getBytes(),
                $this->ownedWorkspaceId,
                '{}',
                'EUR',
                '2026-07-15 12:00:00',
            ],
            [
                ParameterType::BINARY,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
            ]
        );
        $this->connection->insert('affiliate', [
            'id' => Uuid::uuid4()->getBytes(),
            'user_id' => $this->userId,
            'code' => 'personal-code',
            'payout_method' => 'paypal',
            'paypal_email' => 'person@example.test',
            'bank_requisites' => 'sensitive-bank-data',
        ], [
            'id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('federated_identity', [
            'provider' => 'example',
            'subject' => 'provider-subject',
            'email_at_link' => 'person@example.test',
            'user_id' => $this->userId,
        ], ['user_id' => ParameterType::BINARY]);

        $tenantConnectionId = Uuid::uuid4()->getBytes();
        $identityId = Uuid::uuid4()->getBytes();
        $credentialId = Uuid::uuid4()->getBytes();
        $this->connection->insert('microsoft_tenant_connection', [
            'id' => $tenantConnectionId,
            'workspace_id' => $this->sharedWorkspaceId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('microsoft_workspace_identity', [
            'id' => $identityId,
            'workspace_id' => $this->sharedWorkspaceId,
            'tenant_connection_id' => $tenantConnectionId,
            'user_id' => $this->userId,
            'object_id' => '0ee7d545-bff0-4e0e-819a-f32c4b45003a',
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'tenant_connection_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('microsoft_delegated_credential', [
            'id' => $credentialId,
            'workspace_id' => $this->sharedWorkspaceId,
            'identity_id' => $identityId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'identity_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('microsoft_token_secret', [
            'id' => Uuid::uuid4()->getBytes(),
            'workspace_id' => $this->sharedWorkspaceId,
            'credential_id' => $credentialId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'credential_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('microsoft_identity_migration_issue', [
            'identity_id' => $identityId,
        ], ['identity_id' => ParameterType::BINARY]);
        $this->connection->insert('workspace_membership', [
            'id' => Uuid::uuid4()->getBytes(),
            'workspace_id' => $this->sharedWorkspaceId,
            'user_id' => $this->userId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);
        $this->connection->insert('sharepoint_document_user_access', [
            'id' => Uuid::uuid4()->getBytes(),
            'workspace_id' => $this->sharedWorkspaceId,
            'user_id' => $this->userId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
        ]);
    }

    private function insertUser(
        string $id,
        string $email,
        string $firstName,
        string $lastName
    ): void {
        $this->connection->insert('user', [
            'id' => $id,
            'email' => $email,
            'password_hash' => 'hash',
            'first_name' => $firstName,
            'last_name' => $lastName,
            'language' => 'en-US',
            'preferences' => '{}',
            'status' => 1,
            'session_version' => 1,
            'created_at' => '2026-07-15 12:00:00',
        ], ['id' => ParameterType::BINARY]);
    }

    private function insertWorkspace(
        string $id,
        string $ownerId,
        string $name,
        ?string $openAiKey
    ): void {
        $this->connection->insert('workspace', [
            'id' => $id,
            'owner_id' => $ownerId,
            'name' => $name,
            'address' => '{"city":"Paris"}',
            'openai_api_key' => $openAiKey,
        ], [
            'id' => ParameterType::BINARY,
            'owner_id' => ParameterType::BINARY,
        ]);
    }

    private function insertFile(string $id, string $objectKey): void
    {
        $this->connection->insert('file', [
            'id' => $id,
            'storage' => 'local',
            'object_key' => $objectKey,
        ], ['id' => ParameterType::BINARY]);
    }

    private function insertLibraryItem(
        string $id,
        string $workspaceId,
        string $userId,
        int $visibility,
        string $title,
        string $fileId
    ): void {
        $this->connection->insert('library_item', [
            'id' => $id,
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'visibility' => $visibility,
            'title' => $title,
            'content' => $title . ' content',
            'model' => 'test-model',
            'state' => 1,
            'discr' => 'document',
            'request_params' => '{"provider_url":"https://secret.invalid"}',
            'created_at' => '2026-07-15 12:00:00',
            'output_file_id' => $fileId,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY,
            'output_file_id' => ParameterType::BINARY,
        ]);
    }

    private function createSchema(): void
    {
        foreach ($this->schemaStatements() as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    private function securityAudit(): SecurityAuditTrail
    {
        $this->connection->executeStatement(
            'CREATE TABLE security_audit_head (id INTEGER PRIMARY KEY,'
            . ' last_hash VARCHAR(64) NOT NULL, updated_at VARCHAR(27) NOT NULL)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE security_audit_log (sequence_id INTEGER PRIMARY KEY'
            . ' AUTOINCREMENT, event_id VARCHAR(32) NOT NULL,'
            . ' occurred_at VARCHAR(27) NOT NULL, event_type VARCHAR(80) NOT NULL,'
            . ' outcome VARCHAR(24) NOT NULL, actor_type VARCHAR(32) NOT NULL,'
            . ' actor_ref VARCHAR(64), subject_type VARCHAR(64) NOT NULL,'
            . ' subject_ref VARCHAR(64), workspace_ref VARCHAR(64),'
            . ' metadata CLOB NOT NULL, build_sha VARCHAR(64) NOT NULL,'
            . ' key_version INTEGER NOT NULL, previous_hash VARCHAR(64) NOT NULL,'
            . ' entry_hash VARCHAR(64) NOT NULL)'
        );
        $this->connection->insert('security_audit_head', [
            'id' => 1,
            'last_hash' => str_repeat('0', 64),
            'updated_at' => '1970-01-01T00:00:00.000000Z',
        ]);

        return new SecurityAuditTrail(
            $this->connection,
            '0123456789abcdef0123456789abcdef01234567',
            [1 => str_repeat('privacy-audit-key-', 2)],
            1,
        );
    }

    private function executor(
        ?VectorStoreInterface $vectors = null,
    ): PrivacyErasureExecutor {
        $subscriptions = new PrivacySubscriptionCanceller(
            $this->em,
            $this->createMock(SubscriptionRepositoryInterface::class),
            $this->createMock(PaymentGatewayFactoryInterface::class),
        );
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $storage = new PrivacyStorageEraser(
            $this->store,
            $this->assets,
            $this->revalidator,
            $vectors ?? $this->createMock(VectorStoreInterface::class),
            $cdn,
            $this->createMock(PrivateStorageInterface::class),
        );

        return new PrivacyErasureExecutor(
            $this->store,
            $this->assets,
            $this->governance,
            $subscriptions,
            $storage,
            new PrivacyDatabaseEraser($this->em, $this->assets),
        );
    }

    /** @return list<string> */
    private function schemaStatements(): array
    {
        return [
            'CREATE TABLE user (id BLOB PRIMARY KEY, email VARCHAR(255) NOT NULL'
            . ', password_hash VARCHAR(255), first_name VARCHAR(255) NOT NULL'
            . ', last_name VARCHAR(255) NOT NULL, phone_number VARCHAR(30)'
            . ', language VARCHAR(5) NOT NULL, api_key_hash VARCHAR(255)'
            . ', api_key_mask VARCHAR(255), ip VARCHAR(255)'
            . ', country_code VARCHAR(255), city_name VARCHAR(255)'
            . ', recovery_token VARCHAR(255), recovery_token_expires_at DATETIME'
            . ', is_email_verified BOOLEAN, email_verification_token VARCHAR(255)'
            . ', preferences CLOB, workspace_cap INTEGER, referred_by BLOB'
            . ', status INTEGER NOT NULL, session_version INTEGER NOT NULL'
            . ', created_at DATETIME NOT NULL, updated_at DATETIME'
            . ', erased_at DATETIME)',
            'CREATE TABLE workspace (id BLOB PRIMARY KEY, owner_id BLOB NOT NULL'
            . ', name VARCHAR(255) NOT NULL, address CLOB'
            . ', openai_api_key VARCHAR(255), openai_api_key_ciphertext CLOB'
            . ', anthropic_api_key VARCHAR(255)'
            . ', anthropic_api_key_ciphertext CLOB)',
            'CREATE TABLE workspace_user (workspace_id BLOB NOT NULL'
            . ', user_id BLOB NOT NULL)',
            'CREATE TABLE subscription (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, canceled_at DATETIME)',
            'CREATE TABLE "order" (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL'
            . ', currency_code VARCHAR(3), status CLOB, trial_period_days INTEGER'
            . ', created_at DATETIME, updated_at DATETIME)',
            'CREATE TABLE stat (id BLOB PRIMARY KEY, workspace_id BLOB)',
            'CREATE TABLE file (id BLOB PRIMARY KEY, storage VARCHAR(255) NOT NULL'
            . ', object_key VARCHAR(255) NOT NULL)',
            'CREATE TABLE library_item (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, user_id BLOB NOT NULL'
            . ', visibility INTEGER NOT NULL, title VARCHAR(255), content CLOB'
            . ', model VARCHAR(255), state INTEGER, discr VARCHAR(32)'
            . ', request_params CLOB, created_at DATETIME, updated_at DATETIME'
            . ', output_file_id BLOB, FOREIGN KEY(output_file_id)'
            . ' REFERENCES file(id), FOREIGN KEY(workspace_id)'
            . ' REFERENCES workspace(id), FOREIGN KEY(user_id) REFERENCES user(id))',
            'CREATE TABLE data_unit (id BLOB PRIMARY KEY, workspace_id BLOB'
            . ', user_id BLOB, visibility INTEGER, file_id BLOB'
            . ', FOREIGN KEY(file_id) REFERENCES file(id))',
            'CREATE TABLE work_folder_context_block (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL)',
            'CREATE TABLE workspace_invitation (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB, email VARCHAR(255))',
            'CREATE TABLE editor_document_session (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB, user_id BLOB)',
            'CREATE TABLE conversation_generation_run (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB, user_id BLOB)',
            'CREATE TABLE federated_identity (provider VARCHAR(32) NOT NULL'
            . ', subject VARCHAR(255) NOT NULL, email_at_link VARCHAR(320)'
            . ', user_id BLOB NOT NULL, PRIMARY KEY(provider, subject))',
            'CREATE TABLE microsoft_tenant_connection (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL)',
            'CREATE TABLE microsoft_workspace_identity (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, tenant_connection_id BLOB NOT NULL'
            . ', user_id BLOB NOT NULL, object_id VARCHAR(36) NOT NULL)',
            'CREATE TABLE microsoft_delegated_credential (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, identity_id BLOB NOT NULL)',
            'CREATE TABLE microsoft_token_secret (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, credential_id BLOB NOT NULL)',
            'CREATE TABLE microsoft_identity_migration_issue ('
            . 'identity_id BLOB PRIMARY KEY)',
            'CREATE TABLE workspace_membership (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, user_id BLOB NOT NULL)',
            'CREATE TABLE sharepoint_document_user_access (id BLOB PRIMARY KEY'
            . ', workspace_id BLOB NOT NULL, user_id BLOB NOT NULL)',
            'CREATE TABLE affiliate (id BLOB PRIMARY KEY, user_id BLOB NOT NULL'
            . ', payout_method VARCHAR(255), paypal_email VARCHAR(255)'
            . ', bank_requisites VARCHAR(255), code VARCHAR(255) NOT NULL)',
            'CREATE TABLE privacy_erasure_request (id BLOB PRIMARY KEY'
            . ', user_id BLOB, subject_digest VARCHAR(64) UNIQUE NOT NULL'
            . ', status VARCHAR(32) NOT NULL, policy_version VARCHAR(64)'
            . ', preview CLOB NOT NULL, counters CLOB NOT NULL'
            . ', failure_code VARCHAR(64), created_at DATETIME NOT NULL'
            . ', updated_at DATETIME NOT NULL, completed_at DATETIME'
            . ', lock_version INTEGER NOT NULL)',
            'CREATE TABLE privacy_erasure_outbox (id BLOB PRIMARY KEY'
            . ', request_id BLOB NOT NULL, step VARCHAR(64) NOT NULL'
            . ', sequence_no INTEGER NOT NULL, status VARCHAR(24) NOT NULL'
            . ', attempts INTEGER NOT NULL, available_at DATETIME NOT NULL'
            . ', locked_at DATETIME, completed_at DATETIME'
            . ', error_code VARCHAR(64), UNIQUE(request_id, step))',
            'CREATE TABLE privacy_erasure_asset (id BLOB PRIMARY KEY'
            . ', request_id BLOB NOT NULL, kind VARCHAR(24) NOT NULL'
            . ', target_id VARCHAR(36) NOT NULL, storage VARCHAR(255)'
            . ', object_key VARCHAR(255), status VARCHAR(24) NOT NULL'
            . ', completed_at DATETIME, UNIQUE(request_id, kind, target_id))',
            'CREATE TABLE privacy_legal_hold (id BLOB PRIMARY KEY'
            . ', subject_digest VARCHAR(64) NOT NULL UNIQUE'
            . ', reason_code VARCHAR(64) NOT NULL'
            . ', policy_version VARCHAR(64) NOT NULL'
            . ', is_active BOOLEAN NOT NULL, decided_at DATETIME NOT NULL'
            . ', expires_at DATETIME, released_at DATETIME)',
        ];
    }
}
