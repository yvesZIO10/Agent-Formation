<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\{MissionAttempts, MissionMandates};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\SseDecoder;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
final class DurableMissionTest extends TestCase
{
    private MissionStore $store;
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
    }
    private function mission(string $key = 'one'): array
    {
        return $this->store->create('mission', 'a', 'owner', $key, ['configuration' => ['sources' => []], 'sources' => [], 'credit_cap' => 100, 'charged_credits' => null, 'session_id' => 'old', 'collaborators' => []], status: 'failed');
    }
    public function testNewAttemptRetainsCumulativeCostAndBusinessOperations(): void
    {
        $attempts = new MissionAttempts($this->store); $mission = $attempts->ensure($this->mission());
        $mission['payload']['current_provider_credits'] = 12.5; $mission = $this->store->save($mission);
        $operation = $this->store->create('operation', 'a', 'owner', 'business-write', ['result' => ['id' => 'remote']], $mission['id'], 'done');
        $resumed = $attempts->begin($mission, ['sources' => []], 'resume');
        self::assertSame($mission['id'], $resumed['id']); self::assertSame(100, $resumed['payload']['credit_cap']);
        self::assertSame(2, $resumed['payload']['attempt_number']); self::assertNull($resumed['payload']['session_id']);
        self::assertSame(12.5, $attempts->previousCost($resumed)); self::assertSame($operation, $this->store->get($operation['id']));
    }
    public function testUncertainWriteBlocksAnotherAttempt(): void
    {
        $attempts = new MissionAttempts($this->store); $mission = $attempts->ensure($this->mission());
        $this->store->create('operation', 'a', 'owner', 'write', [], $mission['id'], 'reconciliation');
        $this->expectExceptionMessage('operation_reconciliation_before_resume'); $attempts->begin($mission, ['sources' => []], 'resume');
    }
    public function testUnexecutedApprovalDoesNotSurviveContextReconstruction(): void
    {
        $attempts = new MissionAttempts($this->store); $mission = $attempts->ensure($this->mission());
        $operation = $this->store->create('operation', 'a', 'owner', 'approved-write', ['fingerprint' => 'old-context'], $mission['id'], 'approved');
        $attempts->begin($mission, ['sources' => []], 'new-context');
        self::assertSame('rejected', $this->store->get($operation['id'])['status']);
        self::assertSame('attempt_context_replaced', $this->store->get($operation['id'])['payload']['rejection_reason']);
    }
    public function testRemovedParticipantRemainsDiscoverableForPrivacy(): void
    {
        $mission = $this->mission(); $mission['payload']['collaborators'] = ['former']; $mission = $this->store->save($mission);
        $mission['payload']['collaborators'] = []; $this->store->save($mission);
        self::assertSame($mission['id'], $this->store->affectedMissions('user', 'former')[0]['id']);
        self::assertSame([], $this->store->affectedMissions('user', 'stranger'));
    }
    public function testStreamDoesNotInvalidateAnApprovalRevisionAndCursorSurvivesPurge(): void
    {
        $mission = $this->mission(); $this->store->appendEvent($mission['id'], 'mission.live', ['delta' => 'a']);
        $cursor = $this->store->events($mission['id'])[0]['sequence'];
        $this->store->save($mission); $this->store->purgeEvents($mission['id']);
        $this->store->appendEvent($mission['id'], 'mission.archived', []);
        self::assertCount(1, $this->store->events($mission['id'], $cursor));
    }
    public function testMandateReplayAndUnusedBudgetSettlementAreIdempotent(): void
    {
        $mandates = new MissionMandates($this->store); $definition = ['credit_cap' => 40];
        $mandate = $mandates->create('a', 'owner', ['accepted' => true, 'per_mission_cap' => 40, 'total_cap' => 60, 'expires_at' => time() + 60, 'mission' => $definition], 'mandate');
        $calls = 0; $launch = function () use (&$calls) { ++$calls; return $this->mission('launch'); };
        $mission = $mandates->admit($mandate['id'], 'a', 'owner', $definition, 'event', $launch);
        $mandates->admit($mandate['id'], 'a', 'owner', $definition, 'event', $launch); self::assertSame(1, $calls);
        try { $mandates->admit($mandate['id'], 'a', 'owner', $definition, 'another', $launch); self::fail('Exceeded envelope'); } catch (MissionException $e) { self::assertSame('mandate_requires_renewal', $e->reason); }
        $mission['payload']['charged_credits'] = 10; $mandates->settle($mission); $mandates->settle($mission);
        self::assertEquals(10, $this->store->get($mandate['id'])['payload']['committed']);
    }
    public function testFailedAdmissionRollsBackMandateEnvelope(): void
    {
        $mandates = new MissionMandates($this->store); $definition = ['credit_cap' => 40];
        $m = $mandates->create('a', 'owner', ['accepted' => true, 'per_mission_cap' => 40, 'total_cap' => 40, 'expires_at' => time() + 60, 'mission' => $definition], 'mandate');
        try { $mandates->admit($m['id'], 'a', 'owner', $definition, 'event', fn () => throw new MissionException('no_credit')); } catch (MissionException) {}
        self::assertEquals(0, $this->store->get($m['id'])['payload']['committed']);
    }
    public function testMandateReplayChecksOwnerBeforeReturningMission(): void
    {
        $mandates = new MissionMandates($this->store); $definition = ['credit_cap' => 40];
        $m = $mandates->create('a', 'owner', ['accepted' => true, 'per_mission_cap' => 40, 'total_cap' => 40, 'expires_at' => time() + 60, 'mission' => $definition], 'mandate');
        $mandates->admit($m['id'], 'a', 'owner', $definition, 'event', fn () => $this->mission());
        $this->expectExceptionMessage('mandate_not_found');
        $mandates->admit($m['id'], 'a', 'another-owner', $definition, 'event', fn () => $this->mission());
    }
    public function testSseHandlesSplitCrLfAndUtf8Frames(): void
    {
        $decoder = new SseDecoder(); $bytes = "data: {\"type\":\"delta\",\"delta\":\"é\"}\r\n\r\n: heartbeat\n\ndata: [DONE]\n\n"; $events = [];
        for ($i = 0; $i < strlen($bytes); ++$i) { $events = [...$events, ...$decoder->push($bytes[$i])]; }
        self::assertSame([['type' => 'delta', 'delta' => 'é']], $events);
    }
    public function testMandateRenewalPreservesOldCommitmentsAndPausesSchedule(): void
    {
        $service = new MissionMandates($this->store); $definition = ['credit_cap' => 40];
        $input = ['accepted' => true, 'per_mission_cap' => 40, 'total_cap' => 80, 'expires_at' => time() + 600, 'mission' => $definition];
        $old = $service->create('a', 'owner', $input, 'first');
        $service->admit($old['id'], 'a', 'owner', $definition, 'work', fn () => $this->mission());
        $trigger = $this->store->create('trigger', 'a', 'owner', 'schedule', ['mandate_id' => $old['id'], 'mission' => $definition], status: 'active');
        $new = $service->renew($old['id'], 'a', 'owner', $input, 'renew');
        self::assertSame($new['id'], $service->renew($old['id'], 'a', 'owner', $input, 'renew')['id']);
        self::assertEquals(40, $this->store->get($old['id'])['payload']['committed']);
        self::assertEquals(0, $new['payload']['committed']); self::assertSame(2, $new['payload']['version']);
        self::assertSame('revoked', $this->store->get($old['id'])['status']);
        self::assertSame('disabled', $this->store->get($trigger['id'])['status']);
        self::assertSame($new['id'], $this->store->get($trigger['id'])['payload']['mandate_id']);
    }
    public function testDailyScheduleKeepsLocalClockAcrossDst(): void
    {
        $before = new \DateTimeImmutable('2026-03-28 09:00:00', new \DateTimeZone('Europe/Paris'));
        $next = \AgentWork\Application\MissionSchedule::next($before->getTimestamp(), 86400, 'Europe/Paris');
        self::assertSame('2026-03-29 09:00', (new \DateTimeImmutable('@' . $next))->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'));
        self::assertSame(23 * 3600, $next - $before->getTimestamp());
    }
    public function testEditedDeliverableInvalidatesSharing(): void
    {
        [$owner, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $doc = new \Ai\Domain\Entities\DocumentEntity($workspace, $owner, new \Ai\Domain\ValueObjects\Model('test'), new \Ai\Domain\ValueObjects\Title('Livrable'));
        $doc->addMeta('agent_mission_id', 'mission');
        $doc->addMeta('agent_share_validation', ['fingerprint' => $doc->missionShareFingerprint()]);
        $doc->setVisibility(\Ai\Domain\ValueObjects\Visibility::WORKSPACE);
        $doc->setContent(new \Ai\Domain\ValueObjects\Content('Contenu modifié'));
        self::assertSame(\Ai\Domain\ValueObjects\Visibility::PRIVATE, $doc->getVisibility());
        $this->expectExceptionMessage('deliverable_review_required'); $doc->setVisibility(\Ai\Domain\ValueObjects\Visibility::WORKSPACE);
    }
    public function testHistoryCursorDoesNotDuplicateRowsWhenNewMessagesArrive(): void
    {
        $mission = $this->mission();
        for ($i = 0; $i < 60; ++$i) { $this->store->create('command', 'a', 'owner', 'message-' . $i, ['text' => (string) $i], $mission['id']); }
        $first = array_slice($this->store->history('a', $mission['id']), 0, 50);
        $this->store->create('command', 'a', 'owner', 'new-message', ['text' => 'new'], $mission['id']);
        $second = $this->store->history('a', $mission['id'], end($first)['id']);
        self::assertCount(10, $second);
        self::assertSame([], array_values(array_intersect(array_column($first, 'id'), array_column($second, 'id'))));
        $other = $this->mission('other');
        $this->expectExceptionMessage('invalid_history_cursor'); $this->store->history('a', $other['id'], $first[0]['id']);
    }
    public function testContinuationChargesOnlyIncrementToRenewedMandate(): void
    {
        $service = new MissionMandates($this->store); $definition = ['credit_cap' => 40, 'sources' => [], 'model' => 'model'];
        $consent = ['accepted' => true, 'per_mission_cap' => 40, 'total_cap' => 80, 'expires_at' => time() + 600, 'mission' => $definition];
        $first = $service->create('a', 'owner', $consent, 'first');
        $mission = $service->admit($first['id'], 'a', 'owner', $definition, 'launch', fn () => $this->mission());
        $mission['payload']['credit_cap'] = 40; $mission['payload']['charged_credits'] = 10; $mission = $this->store->save($mission);
        $service->settle($mission); $renewed = $service->renew($first['id'], 'a', 'owner', $consent, 'renew');
        $this->store->transaction(fn () => $service->continueMission($mission, $definition, $renewed['id'], 'continue'));
        self::assertEquals(30, $this->store->get($renewed['id'])['payload']['committed']);
        $mission['payload']['charged_credits'] = 25; $service->settle($mission); $service->settle($mission);
        self::assertEquals(10, $this->store->get($first['id'])['payload']['committed']);
        self::assertEquals(15, $this->store->get($renewed['id'])['payload']['committed']);
    }
}
