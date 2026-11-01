<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
final class MissionStoreTest extends TestCase
{
    private MissionStore $store;
    private \Doctrine\DBAL\Connection $db;
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db = $db;
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
    }
    public function testConversationCostsProjectOnlySettledDeltasAndRollBackOnStaleRevision(): void
    {
        $this->db->executeStatement('CREATE TABLE library_item (id BLOB PRIMARY KEY, workspace_id BLOB, discr TEXT, used_credit_count NUMERIC)');
        $conversation = \Ramsey\Uuid\Uuid::uuid7(); $workspace = \Ramsey\Uuid\Uuid::uuid7();
        $this->db->insert('library_item', ['id' => $conversation->getBytes(), 'workspace_id' => $workspace->getBytes(), 'discr' => 'conversation', 'used_credit_count' => 7]);
        $mission = $this->store->create('mission', $workspace->toString(), 'owner', 'cost', ['conversation_id' => $conversation->toString(), 'charged_credits' => 35.357685]);
        $stale = $mission;
        $mission = $this->store->save($mission);
        $mission = $this->store->save($mission);
        self::assertEqualsWithDelta(42.357685, $this->db->fetchOne('SELECT used_credit_count FROM library_item'), 0.000000001);
        try { $this->store->save($stale); self::fail('Stale revision must fail'); } catch (MissionException $e) { self::assertSame('concurrent_update_retry', $e->reason); }
        self::assertEqualsWithDelta(42.357685, $this->db->fetchOne('SELECT used_credit_count FROM library_item'), 0.000000001);
        $mission['payload']['charged_credits'] = 40;
        $mission = $this->store->save($mission);
        $mission['payload']['refunded_credits'] = 2;
        $this->store->save($mission);
        self::assertEquals(45, $this->db->fetchOne('SELECT used_credit_count FROM library_item'));
    }
    public function testTheDailyReportCountsWhatFinishedThatDayAcrossEveryWorkspace(): void
    {
        $start = strtotime('2026-09-14 00:00:00 UTC');
        $finished = [];
        foreach ([
            ['a', 'hier', $start - 3600],
            ['a', 'ce-jour', $start + 7200],
            ['b', 'autre-espace', $start + 7300],
            ['a', 'demain', $start + 86400 + 60],
        ] as [$workspace, $key, $at]) {
            $row = $this->store->create('mission', $workspace, 'owner', $key, ['finished_at' => $at, 'charged_credits' => 2.5]);
            $finished[$key] = $row['id'];
        }
        // Terminée sans montant : elle compte dans le rapport, pas dans le total.
        $pending = $this->store->create('mission', 'a', 'owner', 'sans-montant', ['finished_at' => $start + 60, 'charged_credits' => null]);
        // Toujours en cours : rien à rapprocher.
        $this->store->create('mission', 'a', 'owner', 'en-cours', ['charged_credits' => null]);

        $day = $this->store->finishedBetween($start, $start + 86400);
        $ids = array_map(static fn (array $row): string => $row['id'], $day);
        sort($ids);
        $expected = [$finished['ce-jour'], $finished['autre-espace'], $pending['id']];
        sort($expected);

        // Un rapprochement quotidien traverse les espaces : la facture du
        // fournisseur, elle, ne les distingue pas.
        self::assertSame($expected, $ids);
    }

    public function testReplayIsTenantScopedAndKeepsOriginalRecord(): void
    {
        $one = $this->store->create('mission', 'a', 'owner', 'key', ['value' => 1]);
        $replay = $this->store->create('mission', 'a', 'owner', 'key', ['value' => 2]);
        $other = $this->store->create('mission', 'b', 'owner', 'key', ['value' => 1]);
        self::assertSame($one, $replay); self::assertNotSame($one['id'], $other['id']);
        $this->expectException(MissionException::class); $this->store->get($one['id'], 'b');
    }
    public function testStaleSaveCannotOverwriteAnApprovalOrPublishAnEvent(): void
    {
        $one = $this->store->create('mission', 'a', 'owner', 'key', []);
        $saved = $this->store->save($one, 'mission.created');
        try { $this->store->save($one, 'bad'); self::fail('Stale revision accepted'); }
        catch (MissionException $e) { self::assertSame('concurrent_update_retry', $e->reason); }
        self::assertSame(2, $saved['revision']); self::assertCount(1, $this->store->events($one['id']));
        self::assertSame([], $this->store->events($one['id'], 2));
    }
    public function testLeaseCannotBeReleasedByAnotherWorker(): void
    {
        $r = $this->store->create('run', 'a', 'owner', 'key', [], status: 'active');
        $token = $this->store->claim($r['id']); self::assertNotNull($token);
        self::assertNull($this->store->claim($r['id']));
        $this->store->release($r['id'], 'wrong'); self::assertNull($this->store->claim($r['id']));
        $this->store->release($r['id'], $token); self::assertNotNull($this->store->claim($r['id']));
    }
    public function testOutboxCreationRollsBackWithMission(): void
    {
        try { $this->store->transaction(function () {
            $m = $this->store->create('mission', 'a', 'owner', 'key', []);
            $this->store->create('command', 'a', 'owner', 'key', [], $m['id']);
            throw new \RuntimeException();
        }); } catch (\RuntimeException) {}
        self::assertSame([], $this->store->list('mission', 'a')); self::assertSame([], $this->store->due('command'));
    }
    public function testFingerprintIgnoresObjectKeyOrderButPreservesArrayOrder(): void
    {
        self::assertSame(MissionStore::fingerprint(['x' => ['b' => 1, 'a' => 2]]), MissionStore::fingerprint(['x' => ['a' => 2, 'b' => 1]]));
        self::assertNotSame(MissionStore::fingerprint([1, 2]), MissionStore::fingerprint([2, 1]));
    }
    public function testGlobalSessionAdmissionDoesNotConfuseAccountsWithConcurrency(): void
    {
        $a = $this->store->create('mission', 'a', 'owner', 'a', []);
        $b = $this->store->create('mission', 'b', 'owner', 'b', []);
        self::assertTrue($this->store->sessionSlot($a, 1));
        self::assertTrue($this->store->sessionSlot($a, 1));
        self::assertFalse($this->store->sessionSlot($b, 1));
        $this->store->releaseSessionSlot($a);
        self::assertTrue($this->store->sessionSlot($b, 1));
    }
    public function testWorkspaceLimitKeepsOneCustomerFromTakingEveryPlace(): void
    {
        $a1 = $this->store->create('mission', 'a', 'owner', 'a1', []);
        $a2 = $this->store->create('mission', 'a', 'owner', 'a2', []);
        $b = $this->store->create('mission', 'b', 'owner', 'b', []);
        self::assertTrue($this->store->sessionSlot($a1, null, 1));
        self::assertFalse($this->store->sessionSlot($a2, null, 1), 'the second job of workspace a waits for its turn');
        self::assertTrue($this->store->sessionSlot($b, null, 1), 'workspace b is not held back by workspace a');
        self::assertFalse($this->store->sessionSlot($a2, 2, 5), 'the platform safety net still applies');
    }
    public function testPausedMissionDoesNotHoldTheSessionSlot(): void
    {
        $a = $this->store->create('mission', 'a', 'owner', 'a', []);
        $b = $this->store->create('mission', 'b', 'owner', 'b', []);
        self::assertTrue($this->store->sessionSlot($a, 1));
        $a = $this->store->get($a['id']); $a['status'] = 'waiting_budget'; $this->store->save($a);
        self::assertTrue($this->store->sessionSlot($b, 1));
    }
    public function testInboxUsesServerOwnedSessionMapping(): void
    {
        $mission = $this->store->create('mission', 'tenant', 'owner', 'mission', []);
        $run = $this->store->create('run', 'tenant', 'owner', 'run', [], $mission['id'], 'active');
        $run['next_at'] = time() + 300; $this->store->save($run);
        $this->store->create('provider_session', 'provider', 'owner', 's_1', [], $mission['id']);
        $event = $this->store->create('inbox', 'provider', 'provider', 'delivery', ['session_id' => 's_1']);
        $this->store->consumeInbox();
        self::assertSame('done', $this->store->get($event['id'])['status']);
        self::assertSame(0, $this->store->get($run['id'])['next_at']);
        $this->store->consumeInbox(); self::assertCount(1, $this->store->due('run'));
    }
}
