<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionAdministration, MissionBillingInterface, MissionCreditCorrections, MissionFinancialReconciliation, MissionMembership, RuntimeComponents};
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;

final class MissionProfilePublicationTest extends TestCase
{
    public function testOverviewSortsNumericMissionDatesAcrossWorkspaces(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()),
            $membership, new ConnectionGrants($store, $em, $membership));
        $service = new MissionAdministration($store, new RuntimeProfile(['workspace_ids' => ['first', 'second']]),
            new AgentsClient(new MockHttpClient(fn () => new MockResponse('{"data":[]}')), 'test'),
            new MissionFinancialReconciliation($store, $access, $this->createMock(MissionBillingInterface::class)),
            new MissionCreditCorrections($store, $access, $em, $this->createMock(BillingService::class)), new RuntimeComponents($store));

        $older = $store->create('mission', 'first', (string) $admin->getId(), 'older', []);
        $newer = $store->create('accounting', 'second', (string) $admin->getId(), 'newer', []);
        $db->update('agent_work_record', ['updated_at' => 9], ['id' => $older['id']]);
        $db->update('agent_work_record', ['updated_at' => 10], ['id' => $newer['id']]);

        $report = $service->overview($admin);
        self::assertSame([$newer['id'], $older['id']], array_column($report['missions'], 'id'));
        self::assertSame([10, 9], array_column($report['missions'], 'updated_at'));
        self::assertTrue($report['provider_connections']['openai_agents']['configured']);
        self::assertFalse($report['provider_connections']['anthropic_managed_agents']['configured']);
    }

    /** Vu le 17/09 : un second clic sur « Publier » ajoutait une capacité identique. */
    public function testPublishingTheSameCapabilityTwiceKeepsOne(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()),
            $membership, new ConnectionGrants($store, $em, $membership));
        $service = new MissionAdministration($store, new RuntimeProfile([]), new AgentsClient(new MockHttpClient(fn () => new MockResponse('{"id":"gpt-5.4-mini"}')), 'test'),
            new MissionFinancialReconciliation($store, $access, $this->createMock(MissionBillingInterface::class)),
            new MissionCreditCorrections($store, $access, $em, $this->createMock(BillingService::class)), new RuntimeComponents($store));
        $profile = ['label' => 'Agent dossier', 'qualified' => true, 'instructions' => 'Travaille en français.', 'tools' => [],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $verification = $service->verifyProfile($admin, ['model' => 'gpt-5.4-mini', 'profile' => $profile], 'verify-one');
        self::assertSame('available', $verification['status'], $verification['reason'] ?? $verification['message']);
        self::assertSame('provider_configuration', $verification['scope']);
        self::assertSame($verification['verification_id'], $service->verifyProfile($admin, ['model' => 'gpt-5.4-mini', 'profile' => $profile], 'verify-one')['verification_id']);
        self::assertCount(1, iterator_to_array($store->all('agent_profile_check', 'platform'), false));
        $input = ['model' => 'gpt-5.4-mini', 'profile' => $profile,
            'combination_fingerprint' => $service->previewProfile($admin, ['model' => 'gpt-5.4-mini', 'profile' => $profile])['combination_fingerprint'],
            'verification_id' => $verification['verification_id']];

        $first = $service->publishProfile($admin, $input, 'clic-1');
        $second = $service->publishProfile($admin, $input, 'clic-2');

        self::assertSame($first['id'], $second['id']);
        self::assertCount(1, iterator_to_array($store->all('runtime_profile', 'platform'), false));

        // Une autre version, puis le retour à la première : elle redevient celle en vigueur.
        $other = ['model' => 'gpt-5.4-mini', 'profile' => ['instructions' => 'Autre.'] + $profile];
        $other['combination_fingerprint'] = $service->previewProfile($admin, $other)['combination_fingerprint'];
        $otherVerification = $service->verifyProfile($admin, ['model' => $other['model'], 'profile' => $other['profile']], 'verify-two');
        self::assertSame('available', $otherVerification['status']);
        $other['verification_id'] = $otherVerification['verification_id'];
        $service->publishProfile($admin, $other, 'clic-3');
        $back = $service->publishProfile($admin, $input, 'clic-4');
        self::assertNotSame($first['id'], $back['id']);
        self::assertSame('Travaille en français.', (new RuntimeProfile(['stage' => 'local'], $store))->model('gpt-5.4-mini')['instructions']);
    }

    public function testVerificationExplainsAProviderConflictWithoutPublishingIt(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()),
            $membership, new ConnectionGrants($store, $em, $membership));
        $service = new MissionAdministration($store, new RuntimeProfile([]), new AgentsClient(new MockHttpClient(fn () => new MockResponse('{"error":{"message":"Session is still closing."}}', ['http_code' => 409])), 'test'),
            new MissionFinancialReconciliation($store, $access, $this->createMock(MissionBillingInterface::class)),
            new MissionCreditCorrections($store, $access, $em, $this->createMock(BillingService::class)), new RuntimeComponents($store));
        $profile = ['label' => 'Agent dossier', 'qualified' => true, 'instructions' => 'Travaille en français.', 'tools' => [],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];

        $verification = $service->verifyProfile($admin, ['model' => 'gpt-5.4-mini', 'profile' => $profile], 'verify-conflict');

        self::assertSame('blocked', $verification['status']);
        self::assertSame('agents_http_409', $verification['reason']);
        self::assertArrayNotHasKey('detail', $verification);
        self::assertSame('Session is still closing.', $store->get($verification['verification_id'], 'platform')['payload']['provider_detail']);
        self::assertStringContainsString('Wait a moment', $verification['message']);
    }

    public function testVerificationSendsNativeAndAvataworkToolsWithoutExecutingThem(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()),
            $membership, new ConnectionGrants($store, $em, $membership));
        $http = new MockHttpClient(function (string $method, string $url, array $options) {
            if ($method === 'DELETE') { return new MockResponse('', ['http_code' => 204]); }
            $body = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('web_search', $body['agent']['tools'][0]['type']);
            self::assertSame(['type' => 'function', 'name' => 'write_summary', 'description' => 'Write a summary', 'parameters' => ['type' => 'object']], $body['agent']['tools'][1]);
            self::assertArrayNotHasKey('input', $body);
            return new MockResponse('{"id":"session_verify"}');
        });
        $service = new MissionAdministration($store, new RuntimeProfile([]), new AgentsClient($http, 'test'),
            new MissionFinancialReconciliation($store, $access, $this->createMock(MissionBillingInterface::class)),
            new MissionCreditCorrections($store, $access, $em, $this->createMock(BillingService::class)), new RuntimeComponents($store));
        $profile = ['label' => 'Agent dossier', 'qualified' => true, 'instructions' => 'Travaille en français.',
            'native_tools' => [['type' => 'web_search']], 'tools' => ['write_summary' => ['description' => 'Write a summary', 'credits' => 0, 'parameters' => ['type' => 'object']]],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];

        $verification = $service->verifyProfile($admin, ['model' => 'gpt-5.4-mini', 'profile' => $profile], 'verify-tools');
        self::assertSame('available', $verification['status'], $verification['reason'] ?? $verification['message']);
    }
}
