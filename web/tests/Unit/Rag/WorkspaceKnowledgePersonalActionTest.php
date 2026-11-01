<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Cron\Application\Services\SchedulerHealthProbe;
use Microsoft\Application\SharePoint\SharePointSourceStatusService;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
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
use Workspace\Domain\ValueObjects\Name;

final class WorkspaceKnowledgePersonalActionTest extends TestCase
{
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (['PINECONE_GLOBAL_ENABLED' => 'true', 'PINECONE_API_VERSION' => '2026-04',
            'PINECONE_REFERENCE_KEY' => 'test-only-reference-key-with-32-characters', 'PINECONE_REGION' => 'eu'] as $key => $value) {
            $this->previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
    }

    /** @dataProvider personalActionScenarios */
    public function testMemberCanPreparePersonalConsentWithoutChangingServiceReadiness(
        string $blocker,
        string $identityMode,
        string $expectedStatus,
        string $expectedReason,
        ?string $expectedAction,
    ): void {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('Test'));
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('Test'));
        $workspace = $owner->createWorkspace(new Name('Shared knowledge'));
        $workspace->addUser($member);
        $plan = new PlanEntity(new Title('Knowledge'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['tools' => ['search_workspace_knowledge' => $blocker !== 'plan']]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
        $tenant = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $client = new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        if ($blocker !== 'no_client') {
            $tenant->configureGraphApplications(new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
                $client, new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'));
        }
        $tenant->activate();
        $identity = $identityMode === 'link' ? null : new MicrosoftWorkspaceIdentityEntity(
            $workspace, $tenant, $member, new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'));
        $credential = $identityMode === 'connected' ? new DelegatedCredentialEntity($workspace, $tenant, $identity, $client) : null;
        $rag = new RagWorkspaceConnectionEntity($workspace);
        $rag->configure($blocker !== 'disabled', [
            'context_api' => $blocker !== 'context',
            'sharepoint_effective_access_v2' => $blocker !== 'security',
        ]);
        if (!in_array($blocker, ['disabled', 'preparing'], true)) { $rag->markReady(); }
        if ($blocker === 'circuit') { $rag->recordFailure('PINECONE_UNAVAILABLE', 1); }
        $references = new OpaqueRagReferenceService($blocker !== 'global');
        $ragConnections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $ragConnections->method('findForWorkspace')->willReturn($rag);
        $providerCredentials = $this->createMock(RagProviderCredentialProviderInterface::class);
        $providerCredentials->method('keyFingerprint')->willReturn($blocker === 'configuration' ? '' : 'fingerprint');
        $platform = new RagPlatformReadinessService($providerCredentials, $references, $ragConnections);
        $options = $this->createMock(OptionRepositoryInterface::class);
        $options->method('ofKey')->willReturn(new \Option\Domain\Entities\OptionEntity(
            new \Option\Domain\ValueObjects\Key('cron'), new \Option\Domain\ValueObjects\Value(json_encode([
                'last_run' => in_array($blocker, ['scheduler', 'no_tenant', 'no_client'], true) ? 1 : time(),
            ], JSON_THROW_ON_ERROR)),
        ));
        $scheduler = new SchedulerHealthProbe($options);
        $tenants = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $tenants->method('listForWorkspace')->willReturn($blocker === 'no_tenant' ? [] : [$tenant]);
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);
        $sources = $this->createMock(SharePointSourceScopeRepositoryInterface::class);
        $sources->method('listForWorkspace')->willReturn([]);
        $documents = $this->createMock(RagRemoteDocumentRepositoryInterface::class);
        $documents->expects(self::never())->method('findReadyForWorkspace');
        $assistants = $this->createMock(RagAssistantBindingRepositoryInterface::class);
        $assistants->expects(self::never())->method('findForWorkspace');
        $service = new WorkspaceKnowledgeAvailabilityService(
            $ragConnections, $assistants, $documents, $tenants, $identities, $credentials, $sources,
            (new ReflectionClass(SharePointSourceStatusService::class))->newInstanceWithoutConstructor(),
            $platform, $scheduler,
            (new ReflectionClass(SharePointEffectiveAccessService::class))->newInstanceWithoutConstructor(),
            new WorkspaceKnowledgePolicyService($references),
        );

        $status = $service->status($member, $workspace);
        self::assertSame($expectedStatus, $status['status']);
        self::assertSame($expectedReason, $status['reason']);
        self::assertSame($expectedAction, $status['personal_action']);
        self::assertSame(0, $status['ready_document_count']);
        self::assertSame(0, $status['source_count']);
        self::assertFalse($service->isReady($member, $workspace), 'The personal consent action must never enable retrieval.');
        if ($blocker === 'configuration') {
            self::assertSame('contact_platform_admin', $status['action'], 'The service remediation must remain visible too.');
        }
    }

    public static function personalActionScenarios(): array
    {
        return [
            'link during scheduler outage' => ['scheduler', 'link', 'unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE', 'link_microsoft'],
            'reconnect during scheduler outage' => ['scheduler', 'reconnect', 'unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE', 'reconnect_microsoft'],
            'link during provider outage' => ['circuit', 'link', 'unavailable', 'KNOWLEDGE_TEMPORARILY_UNAVAILABLE', 'link_microsoft'],
            'reconnect during provider outage' => ['circuit', 'reconnect', 'unavailable', 'KNOWLEDGE_TEMPORARILY_UNAVAILABLE', 'reconnect_microsoft'],
            'link during platform configuration' => ['configuration', 'link', 'action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'link_microsoft'],
            'reconnect during platform configuration' => ['configuration', 'reconnect', 'action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'reconnect_microsoft'],
            'link during preparation' => ['preparing', 'link', 'preparing', 'KNOWLEDGE_PREPARING', 'link_microsoft'],
            'reconnect during preparation' => ['preparing', 'reconnect', 'preparing', 'KNOWLEDGE_PREPARING', 'reconnect_microsoft'],
            'connected member gets no consent prompt' => ['scheduler', 'connected', 'unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE', null],
            'plan gate' => ['plan', 'link', 'disabled', 'WORKSPACE_KNOWLEDGE_NOT_INCLUDED', null],
            'global gate' => ['global', 'link', 'disabled', 'KNOWLEDGE_DISABLED', null],
            'activation gate' => ['disabled', 'link', 'action_required', 'WORKSPACE_KNOWLEDGE_DISABLED', null],
            'protocol gate' => ['context', 'link', 'action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', null],
            'security gate' => ['security', 'link', 'action_required', 'SHAREPOINT_EFFECTIVE_ACCESS_APPROVAL_REQUIRED', null],
            'no tenant cannot consent' => ['no_tenant', 'link', 'unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE', null],
            'no client cannot consent' => ['no_client', 'link', 'unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE', null],
        ];
    }
}
