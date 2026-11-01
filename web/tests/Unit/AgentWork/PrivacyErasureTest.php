<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\Privacy\AgentsPrivacyErasureAdapter;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
final class PrivacyErasureTest extends TestCase
{
    public function testErasureRedactsAnotherOwnersOpinionAndPreservesDecisionReferences(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) { $db->executeStatement("CREATE TABLE $table (id INT)"); }
        $db->executeStatement('CREATE TABLE privacy_legal_hold (subject_digest TEXT, is_active INT, expires_at TEXT)');
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class); $em->method('getConnection')->willReturn($db);
        $guard = new \AgentWork\Application\MissionPrivacyGuard($db, new \User\Infrastructure\Privacy\PrivacyGovernance($em), new \User\Infrastructure\Privacy\PrivacySubjectHasher('test-only-key'));
        $subject = '00000000-0000-4000-8000-000000000001'; $digest = $guard->subjectDigest($subject);
        $store = new MissionStore($db);
        $opinion = $store->create('privacy_review', 'ws', 'another-owner', 'opinion', ['reason' => 'Secret personnel', 'subject_digests' => [$digest]], 'document', 'awaiting_platform');
        $decision = $store->create('privacy_decision', 'ws', $subject, 'decision', ['reason' => 'Secret personnel', 'fingerprint' => 'reviewed-version'], 'another-document', 'approved');
        $http = new MockHttpClient(function () { self::fail('No remote resource needs deletion'); });
        $adapter = new AgentsPrivacyErasureAdapter($store, new AgentsClient($http, 'test'), $db, $em, $guard);
        $adapter->erase($subject); $adapter->erase($subject);
        self::assertSame('withdrawn', $store->get($opinion['id'])['status']);
        self::assertSame('approved', $store->get($decision['id'])['status']);
        self::assertSame('reviewed-version', $store->get($decision['id'])['payload']['fingerprint']);
        self::assertSame([], $store->owned($subject));
        self::assertStringNotContainsString('Secret personnel', MissionStore::json([$store->get($opinion['id']), $store->get($decision['id'])]));
    }
    public function testErasureRetainsOnlyOwnerFreeAccountingAndUnknownOperationCosts(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'ws', 'erased-person', 'mission', ['prompt' => 'Secret personnel', 'configuration' => ['instructions' => 'Secret'],
            'credit_cap' => 5, 'charged_credits' => null, 'reservations' => [['id' => 'billing-reference', 'amount' => 5]]]);
        $operation = $store->create('operation', 'ws', 'erased-person', 'operation', ['arguments' => ['email' => 'personal@example.test'], 'result' => ['text' => 'Secret', 'credits' => null]], $mission['id'], 'done');
        $http = new MockHttpClient(function () { self::fail('No remote resource needs deletion'); });
        $adapter = new AgentsPrivacyErasureAdapter($store, new AgentsClient($http, 'test-key'), $db);
        $adapter->erase('erased-person'); $adapter->erase('erased-person');
        self::assertSame([], $store->owned('erased-person'));
        $archives = $store->list('accounting', 'ws'); self::assertCount(1, $archives);
        self::assertSame(\AgentWork\Application\MissionAccountingArchive::OWNER, $archives[0]['owner_id']);
        self::assertSame('billing-reference', $archives[0]['payload']['reservations'][0]['id']);
        self::assertSame([['id' => $operation['id'], 'status' => 'done', 'credits' => null]], $archives[0]['payload']['operations']);
        self::assertStringNotContainsString('Secret', MissionStore::json($archives));
        self::assertStringNotContainsString('erased-person', MissionStore::json($archives));
        self::assertStringNotContainsString('personal@example', MissionStore::json($archives));
    }
    public function testErasureFindsAnAccountingAuthorAfterTheMissionWasArchived(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $journal = $store->create('credit_correction', 'ws', \AgentWork\Application\MissionAccountingArchive::OWNER, 'correction',
            ['actor_reference' => hash('sha256', 'former-operator'), 'evidence' => 'Secret personnel', 'refunded_credits' => 8, 'fingerprint' => 'idempotent'], 'archive', 'done');
        $http = new MockHttpClient(function () { self::fail('No provider request expected'); });
        $adapter = new AgentsPrivacyErasureAdapter($store, new AgentsClient($http, 'test-key'), $db);
        $adapter->erase('former-operator'); $adapter->erase('former-operator');
        $payload = $store->get($journal['id'])['payload'];
        self::assertSame(8, $payload['refunded_credits']); self::assertSame('idempotent', $payload['fingerprint']);
        self::assertTrue($payload['personal_evidence_erased']); self::assertArrayNotHasKey('evidence', $payload); self::assertArrayNotHasKey('actor_reference', $payload);
    }
    public function testActiveWorkerBlocksDeletionAndRevokesBeforeRetry(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'ws', 'owner', 'mission', ['session_id' => 's_1', 'context_revoked' => false]);
        $run = $store->create('run', 'ws', 'owner', 'run', [], $mission['id']);
        $lease = $store->claim($run['id'], 300);
        $calls = 0;
        $http = new MockHttpClient(function ($method, $url) use (&$calls) {
            ++$calls; self::assertSame('DELETE', $method);
            self::assertSame('https://api.openai.com/v1/agents/sessions/s_1', $url);
            return new MockResponse('', ['http_code' => 404]);
        });
        $adapter = new AgentsPrivacyErasureAdapter($store, new AgentsClient($http, 'test-key'), $db);
        try { $adapter->erase('owner'); self::fail('Active worker must be drained'); }
        catch (MissionException $e) { self::assertSame('mission_erasure_busy', $e->reason); }
        self::assertSame(0, $calls);
        self::assertTrue($store->get($mission['id'])['payload']['context_revoked']);
        $store->release($run['id'], $lease);
        $adapter->erase('owner');
        self::assertSame(1, $calls); self::assertSame([], $store->owned('owner'));
        $adapter->erase('owner'); self::assertSame(1, $calls);
    }

    public function testCrossOwnerErasureRemovesOperationalContentAndKeepsMinimalUsage(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'ws', 'retained-owner', 'retained', ['prompt' => 'Contains contributor data', 'collaborators' => ['erased-contributor'], 'sources' => []]);
        $store->create('vault', 'ws', 'system', 'vault', ['beneficiary_id' => 'erased-contributor', 'gateway_url' => 'https://secret.example'], $mission['id']);
        $usage = $store->create('usage', 'ws', 'erased-contributor', 'usage', ['attempt_id' => 'a1', 'model' => 'model', 'input_tokens' => 10, 'output_tokens' => 2, 'provider_user' => 'erased-contributor'], $mission['id'], 'done');
        $store->indexDependencies($mission);
        $http = new MockHttpClient(function () { self::fail('No remote resource needs deletion'); });
        (new AgentsPrivacyErasureAdapter($store, new AgentsClient($http, 'test-key'), $db))->erase('erased-contributor');
        self::assertSame([], iterator_to_array($store->all('vault', 'ws', $mission['id']), false));
        $retainedUsage = $store->get($usage['id']);
        self::assertSame('retained-owner', $retainedUsage['owner_id']);
        self::assertSame(10, $retainedUsage['payload']['input_tokens']);
        self::assertArrayNotHasKey('provider_user', $retainedUsage['payload']);
        self::assertTrue($retainedUsage['payload']['personal_metadata_erased']);
        self::assertStringNotContainsString('erased-contributor', MissionStore::json($store->get($mission['id'])));
    }
}
