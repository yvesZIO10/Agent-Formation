<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionAccountingArchive, MissionBilling, MissionCreditCorrections, MissionMembership};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Billing\Domain\Services\{BillingService, ByokCreditEligibility, UsageWindowService};
use Doctrine\DBAL\{DriverManager, ParameterType};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Ramsey\Uuid\Uuid;
use Tests\Support\Fixtures;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

final class CreditCorrectionsTest extends TestCase
{
    public function testLateOverageAndConfirmedRefundKeepTheOriginalSettlementAndSurviveArchival(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $db->executeStatement('CREATE TABLE credit_reservation (id BLOB PRIMARY KEY, workspace_id BLOB, status TEXT, actual_credit_count REAL, estimated_credit_count REAL, model TEXT)');
        $store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace();
        $db->executeStatement('CREATE TABLE workspace (id BLOB PRIMARY KEY, credit_count NUMERIC)');
        $db->insert('workspace', ['id' => $workspace->getId()->getValue()->getBytes(), 'credit_count' => 1000], ['id' => ParameterType::BINARY]);
        $id = Uuid::uuid7();
        $db->insert('credit_reservation', ['id' => $id->getBytes(), 'workspace_id' => $workspace->getId()->getValue()->getBytes(), 'status' => 'settled', 'actual_credit_count' => 20, 'estimated_credit_count' => 30, 'model' => MissionBilling::LEDGER_MODEL], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($workspace); $em->method('getConnection')->willReturn($db);
        $em->expects(self::never())->method('refresh');
        $em->method('flush')->willReturnCallback(static function () use ($db, $workspace): void {
            $db->executeStatement('UPDATE workspace SET credit_count = ? WHERE id = ?', [$workspace->getCreditCount()->value, $workspace->getId()->getValue()->getBytes()], [ParameterType::STRING, ParameterType::BINARY]);
        });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $billing = new BillingService(new UsageWindowService(), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class));
        $service = new MissionCreditCorrections($store, $access, $em, $billing);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'mission', [
            'charged_credits' => 20, 'credit_cap' => 30, 'reservations' => [['id' => $id->toString(), 'amount' => 30]],
        ], status: 'succeeded');
        $attempt = $store->create('attempt', $mission['workspace_id'], $mission['owner_id'], 'attempt', ['number' => 1], $mission['id']);
        $operation = $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'operation', ['attempt_id' => $attempt['id'], 'result' => ['credits' => 0]], $mission['id'], 'done');
        $overage = $service->record($mission, ['corrected_provider_credits' => 27, 'evidence' => 'invoice:one'], 'operator', 'one');
        self::assertEquals(7, $overage['payload']['absorbed_credits']);
        self::assertEquals(1000, $workspace->getCreditCount()->value);
        // Another transaction may have changed the wallet since it was hydrated.
        // The restitution must use the persisted balance, not this stale snapshot.
        $workspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(1));
        $input = ['corrected_provider_credits' => 12, 'evidence' => 'invoice:two', 'previous_correction_id' => $overage['id'], 'confirm_overcharge' => true, 'attempt_id' => $attempt['id'], 'operation_id' => $operation['id']];
        $refund = $service->record($mission, $input, 'operator', 'two');
        self::assertEquals(8, $refund['payload']['refunded_credits']);
        self::assertSame(['attempt_id' => $attempt['id'], 'operation_id' => $operation['id']], $refund['payload']['attribution']);
        self::assertSame($refund['id'], $service->record($mission, $input, 'operator', 'two')['id']);
        self::assertEquals(1008, $workspace->getCreditCount()->value);
        self::assertEquals(20, $store->get($mission['id'])['payload']['charged_credits']);
        self::assertEquals(20, $db->fetchOne('SELECT actual_credit_count FROM credit_reservation'));
        $archive = (new MissionAccountingArchive($store))->preserve($store->get($mission['id']));
        self::assertCount(2, $store->list('credit_correction', $mission['workspace_id'], $archive['id']));
        $store->delete($attempt['id']); $store->delete($operation['id']);
        $final = $service->record($archive, ['corrected_provider_credits' => 0, 'evidence' => 'invoice:three', 'previous_correction_id' => $refund['id'], 'confirm_overcharge' => true, 'attempt_id' => $attempt['id'], 'operation_id' => $operation['id']], 'operator', 'three');
        self::assertSame($refund['payload']['attribution'], $final['payload']['attribution']);
        self::assertEquals(12, $final['payload']['refunded_credits']);
        self::assertEquals(1020, $workspace->getCreditCount()->value);
        self::assertEquals(20, $store->get($archive['id'])['payload']['refunded_credits']);
        try {
            $service->record($archive, ['corrected_provider_credits' => 0, 'evidence' => 'stale'], 'operator', 'four');
            self::fail('A stale review must not supersede a later correction.');
        } catch (\AgentWork\Domain\MissionException $e) { self::assertSame('correction_review_stale', $e->reason); }
        self::assertCount(3, $store->list('credit_correction', $mission['workspace_id'], $archive['id']));
    }
}
