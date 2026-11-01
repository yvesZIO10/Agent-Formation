<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\{MissionCleanup, MissionPrivacyGuard, MissionRetention, MissionRetentionRules};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use User\Infrastructure\Privacy\{PrivacyGovernance, PrivacySubjectHasher};
final class MissionRetentionTest extends TestCase
{
    public function testArchiveExpirySurvivesMissionDeletionAndRespectsLegalHold(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) { $db->executeStatement("CREATE TABLE $table (id INT)"); }
        $db->executeStatement('CREATE TABLE privacy_legal_hold (subject_digest TEXT, is_active INT, expires_at TEXT)');
        $em = $this->createMock(EntityManagerInterface::class); $em->method('getConnection')->willReturn($db);
        $store = new MissionStore($db);
        $guard = new MissionPrivacyGuard($db, new PrivacyGovernance($em), new PrivacySubjectHasher('test-only-key'));
        $mission = $store->create('mission', 'ws', 'owner', 'archived', ['reservations' => [['id' => 'ledger-ref']], 'charged_credits' => 20, 'finished_at' => time() - 10,
            'privacy_subject_digests' => ['held-subject'], 'retention' => MissionRetentionRules::resolve(['version' => 'fixture', 'platform' => ['accounting' => ['days' => 0]]], 'ws', null)]);
        $archive = (new \AgentWork\Application\MissionAccountingArchive($store))->preserve($mission);
        $store->delete($mission['id']);
        $job = $store->list('accounting_retention', 'ws', $archive['id'])[0];
        $db->insert('privacy_legal_hold', ['subject_digest' => 'held-subject', 'is_active' => 1]);
        $service = new MissionRetention($store, $guard, $em); $service->dispatch();
        self::assertSame('privacy_legal_hold', $store->get($job['id'])['payload']['error']);
        self::assertSame(20, $store->get($archive['id'])['payload']['charged_credits']);
        $db->executeStatement('UPDATE privacy_legal_hold SET is_active = 0');
        $job = $store->get($job['id']); $job['next_at'] = 0; $store->save($job); $service->dispatch();
        self::assertSame('done', $store->get($job['id'])['status']);
        self::assertSame([], $store->list('accounting', 'ws'));
        $legacy = $store->create('accounting', 'ws', \AgentWork\Application\MissionAccountingArchive::OWNER, 'legacy', ['charged_credits' => 10]);
        $service->dispatch();
        self::assertSame('blocked', $store->list('accounting_retention', 'ws', $legacy['id'])[0]['status']);
        self::assertSame(10, $store->get($legacy['id'])['payload']['charged_credits']);
    }
    public function testTraceDeadlineDoesNotWaitForUsageOrDeleteProviderEarly(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) { $db->executeStatement("CREATE TABLE $table (id INT)"); }
        $db->executeStatement('CREATE TABLE privacy_legal_hold (subject_digest TEXT, is_active INT, expires_at TEXT)');
        $em = $this->createMock(EntityManagerInterface::class); $em->method('getConnection')->willReturn($db);
        $store = new MissionStore($db); $calls = 0;
        $guard = new MissionPrivacyGuard($db, new PrivacyGovernance($em), new PrivacySubjectHasher('test-only-key'));
        $http = new MockHttpClient(function ($method, $url) use (&$calls) { ++$calls; self::assertSame('DELETE', $method); self::assertStringEndsWith('/agents/sessions/s_1', $url); return new MockResponse('', ['http_code' => 404]); });
        $cleanup = new MissionCleanup($store, new AgentsClient($http, 'test'), $guard);
        $mission = $store->create('mission', 'workspace', '00000000-0000-4000-8000-000000000001', 'mission',
            ['prompt' => 'Contenu confidentiel', 'configuration' => ['model' => 'test', 'instructions' => 'Secret', 'profile' => ['instructions' => 'Autre secret']],
                'sources' => [], 'charged_credits' => null, 'session_id' => 's_1', 'session_creation_started' => true]);
        $traceJob = $store->create('cleanup', 'workspace', 'owner', 'traces', ['category' => 'traces'], $mission['id']);
        $cleanup->dispatch();
        $after = $store->get($mission['id']);
        self::assertSame('done', $store->get($traceJob['id'])['status']);
        self::assertSame(0, $calls);
        self::assertSame('s_1', $after['payload']['session_id']);
        self::assertNull($after['payload']['charged_credits']);
        self::assertSame('partial', $after['payload']['cleanup_status']);
        self::assertStringNotContainsString('Secret', MissionStore::json($after));
        $providerJob = $store->create('cleanup', 'workspace', 'owner', 'provider', ['category' => 'provider'], $mission['id']);
        $db->insert('privacy_legal_hold', ['subject_digest' => $after['payload']['privacy_subject_digests'][0], 'is_active' => 1]);
        $cleanup->dispatch(); self::assertSame(0, $calls);
        self::assertSame('privacy_legal_hold', $store->get($providerJob['id'])['payload']['error']);
        $db->executeStatement('UPDATE privacy_legal_hold SET is_active = 0');
        $retry = $store->get($providerJob['id']); $retry['next_at'] = 0; $store->save($retry);
        $cleanup->dispatch(); self::assertSame(1, $calls);
        self::assertSame('done', $store->get($mission['id'])['payload']['cleanup_status']);
    }
    public function testDeadlinesAreIndependentAndSchedulingIsIdempotent(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $rules = MissionRetentionRules::resolve(['version' => 'test', 'platform' => ['traces' => ['days' => 1], 'provider' => ['days' => 2], 'accounting' => ['days' => 10]]], 'ws', null);
        $mission = $store->create('mission', 'ws', 'owner', 'mission', ['finished_at' => 1000, 'retention' => $rules]);
        MissionRetention::schedule($store, $mission); MissionRetention::schedule($store, $mission);
        $jobs = $store->list('retention', 'ws'); self::assertCount(4, $jobs);
        $byCategory = array_column($jobs, null, 'id');
        foreach ($jobs as $job) {
            if ($job['payload']['category'] === 'deliverables') { self::assertSame('blocked', $job['status']); }
            if ($job['payload']['category'] === 'traces') { self::assertSame(87400, $job['next_at']); }
            if ($job['payload']['category'] === 'provider') { self::assertSame(173800, $job['next_at']); }
        }
    }
    public function testIncompleteLegacyJobCannotEraseBeforeItsConfiguredDeadline(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) { $db->executeStatement("CREATE TABLE $table (id INT)"); }
        $db->executeStatement('CREATE TABLE privacy_legal_hold (subject_digest TEXT, is_active INT, expires_at TEXT)');
        $em = $this->createMock(EntityManagerInterface::class); $em->method('getConnection')->willReturn($db);
        $store = new MissionStore($db); $anchor = time();
        $guard = new MissionPrivacyGuard($db, new PrivacyGovernance($em), new PrivacySubjectHasher('test-only-key'));
        $mission = $store->create('mission', 'workspace', '00000000-0000-4000-8000-000000000001', 'm', ['finished_at' => $anchor, 'execution_status' => 'succeeded',
            'retention' => MissionRetentionRules::resolve(['version' => 'v1', 'platform' => ['traces' => ['days' => 2]]], 'workspace', null)]);
        $trace = $store->create('retention', 'workspace', 'owner', 'incomplete-traces', ['category' => 'traces', 'anchor' => $anchor, 'attempt_number' => 1], $mission['id']);
        $provider = $store->create('retention', 'workspace', 'owner', 'incomplete-provider', ['category' => 'provider', 'anchor' => $anchor, 'attempt_number' => 1], $mission['id']);
        (new MissionRetention($store, $guard, $em))->dispatch();
        self::assertSame($anchor + 2 * 86400, $store->get($trace['id'])['next_at']);
        self::assertSame('blocked', $store->get($provider['id'])['status']);
        self::assertSame([], $store->list('cleanup', 'workspace'));
    }
}
