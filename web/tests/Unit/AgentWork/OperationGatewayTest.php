<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionApprovalReviewer, MissionApprovalReviewerInterface, MissionMembership, MissionTools, MissionToolRegistryInterface, OperationGateway, PortiaAccess};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
final class OperationGatewayTest extends TestCase
{
    /** In-memory fixture for the publication contract; no operational proof or provider call. */
    private static function modelFixture(): array
    {
        $profile = ['qualified' => true, 'credits' => ['input' => 1, 'cached_input' => 0, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['passed' => true, 'evidence' => 'unit-test publication fixture', 'fingerprint' => RuntimeProfile::combination('test', $profile)];
        return $profile;
    }
    private MissionStore $store;
    private MissionAccess $access;
    private MissionToolRegistryInterface $tools;
    private OperationGateway $gateway;
    private array $mission;
    public function testNativeConsentCannotGrantAnUnrelatedBusinessTool(): void
    {
        $op = $this->store->create('operation', $this->mission['workspace_id'], $this->mission['owner_id'], 'native-fixture',
            ['name' => 'write', 'fingerprint' => 'fp', 'native_provider' => 'anthropic_managed_agents'], $this->mission['id'], 'waiting_approval');
        $this->expectExceptionMessage('native_tool_requires_individual_confirmation');
        $this->gateway->approve($op, 'owner', 'fp', true, '', true);
    }
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class, $id) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $this->access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($this->store, $em, $membership));
        $this->mission = $this->store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'test',
            // Ces gardes portent sur la mécanique d'approbation : la demande de
            // référence est donc en mode « Manuel », celui qui la demande.
            ['sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 5, 'authorization_mode' => 'manual',
                'configuration' => ['connections' => []]], status: 'running');
        $this->tools = $this->createMock(MissionToolRegistryInterface::class);
        $this->tools->method('definition')->willReturn(['read_only' => false, 'credits' => 2]);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $this->gateway = new OperationGateway($this->store, $this->tools, $this->access, $profile);
    }
    public function testApprovedWriteReplaysWithoutSecondBusinessOperation(): void
    {
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'created', 'credits' => 2]);
        $r = $this->gateway->call($this->mission, 'write', ['content' => 'one'], 'key');
        self::assertSame('approval_required', $r['status']);
        $op = $this->store->get($r['operation_id']);
        $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        self::assertSame('done', $this->gateway->call($this->mission, 'write', ['content' => 'one'], 'key')['status']);
        self::assertSame('done', $this->gateway->call($this->mission, 'write', ['content' => 'one'], 'key')['status']);
    }
    public function testReconciliationCannotRaceAnExecutingOperationAndIsIdempotent(): void
    {
        $op = $this->store->create('operation', $this->mission['workspace_id'], $this->mission['owner_id'], 'lost-write', [], $this->mission['id'], 'executing');
        $lease = $this->store->claim($op['id'], 120); $service = new \AgentWork\Application\OperationReconciliation($this->store);
        try { $service->record($op, 'done', ['output' => 'confirmed', 'credits' => 1], 'proof', 'operator', 'review'); self::fail('An active write cannot be reconciled concurrently'); }
        catch (MissionException $error) { self::assertSame('operation_still_running', $error->reason); }
        $this->store->release($op['id'], $lease);
        $result = $service->record($op, 'done', ['output' => 'confirmed', 'credits' => 1], 'proof', 'operator', 'review');
        self::assertSame($result['id'], $service->record($op, 'done', ['output' => 'confirmed', 'credits' => 1], 'proof', 'operator', 'review')['id']);
        self::assertSame('done', $result['status']); self::assertCount(1, $this->store->list('operation_review', $this->mission['workspace_id']));
    }
    public function testImportFromTheProviderConsoleOnlyPrefillsNameInstructionsAndModel(): void
    {
        [, $owner] = $this->access->identities($this->mission); $owner->setRole(\User\Domain\ValueObjects\Role::ADMIN);
        $calls = 0; $http = new \Symfony\Component\HttpClient\MockHttpClient(function ($method, $url) use (&$calls) {
            ++$calls; self::assertSame('GET', $method); self::assertStringEndsWith('/agents/agent_test', $url);
            return new \Symfony\Component\HttpClient\Response\MockResponse(MissionStore::json(['model' => 'test', 'name' => 'Import', 'instructions' => 'Consigne', 'tools' => [['secret' => 'must-not-import']]]));
        });
        $financial = new \AgentWork\Application\MissionFinancialReconciliation($this->store, $this->access, $this->createMock(\AgentWork\Application\MissionBillingInterface::class));
        $corrections = new \AgentWork\Application\MissionCreditCorrections($this->store, $this->access, $this->createMock(EntityManagerInterface::class), $this->createMock(\Billing\Domain\Services\BillingService::class));
        $service = new \AgentWork\Application\MissionAdministration($this->store, new RuntimeProfile([]), new \AgentWork\Infrastructure\OpenAi\AgentsClient($http, 'test-key'), $financial, $corrections,
            new \AgentWork\Application\RuntimeComponents($this->store));
        // L'import préremplit un nouvel Agent : nom, consignes, modèle, jamais les outils ni les accès.
        self::assertSame(['name' => 'Import', 'instructions' => 'Consigne', 'model' => 'test'], $service->import($owner, 'agent_test'));
        self::assertSame(1, $calls);
    }
    public function testChangedContentCannotReuseApproval(): void
    {
        $this->tools->expects(self::never())->method('execute');
        $this->gateway->call($this->mission, 'write', ['content' => 'one'], 'key');
        $this->expectExceptionMessage('operation_payload_mismatch');
        $this->gateway->call($this->mission, 'write', ['content' => 'changed'], 'key');
    }
    public function testAMandateStillNeedsAConsentAndADate(): void
    {
        $mandates = new \AgentWork\Application\MissionMandates($this->store);
        $definition = ['model' => 'test', 'prompt' => 'Test', 'sources' => [], 'tools' => []];

        // Un seul des deux montants n'est pas un mandat borné : refusé.
        try {
            $mandates->create('ws', 'owner', ['accepted' => true, 'expires_at' => time() + 600, 'mission' => $definition, 'total_cap' => 10], 'moitie');
            self::fail('Un montant seul ne décrit pas une borne.');
        } catch (MissionException $error) {
            self::assertSame('bounded_mandate_required', $error->reason);
        }

        $this->expectExceptionMessage('bounded_mandate_required');
        $mandates->create('ws', 'owner', ['accepted' => true, 'mission' => $definition], 'sans-date');
    }

    public function testTheMissionsScreenLeavesChatRequestsToTheirConversation(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission); $ws = (string) $workspace->getId();
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$ws], 'stage' => 'recette', 'max_concurrent_missions' => 3,
            'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1, 'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class); $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class); $billing->method('reserve')->willReturn('reservation');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));
        $definition = ['model' => 'test', 'sources' => [], 'tools' => []];

        $service->create($workspace, $owner, $definition + ['prompt' => 'Depuis le chat'], 'chat-1', 'chat');
        $service->create($workspace, $owner, $definition + ['prompt' => 'Depuis l’écran'], 'manual-1', 'manual');
        $service->create($workspace, $owner, $definition + ['prompt' => 'Sans témoin'], 'auto-1', 'trigger-1');

        $everything = array_column($service->visible($workspace, $owner), 'prompt');
        $screen = array_column($service->visible($workspace, $owner, 0, '', 50, true), 'prompt');

        // La liste complète reste disponible : c'est elle qu'on répète.
        self::assertContains('Depuis le chat', $everything);
        self::assertContains('Sans témoin', $everything);
        // L'écran, lui, laisse au chat ce qui y est né.
        self::assertEqualsCanonicalizing(['Depuis l’écran', 'Sans témoin'], $screen);

        // Le panneau d'une conversation ne lit que ses propres demandes.
        $service->create($workspace, $owner, $definition + ['prompt' => 'Dans la conversation', 'conversation_id' => 'conv-1'], 'chat-2', 'chat');
        self::assertSame(['Dans la conversation'], array_column($service->visible($workspace, $owner, 0, '', 50, false, 'conv-1'), 'prompt'));
        self::assertSame([], $service->visible($workspace, $owner, 0, '', 50, false, 'conv-2'));
    }

    public function testResumeKeepsTheInstructionsTheWorkWasAcceptedOn(): void
    {
        // Les consignes d'un assistant en mode agent vivent dans la version
        // publiée, pas dans une source. La reprise reconstruit depuis le profil
        // technique : sans conservation explicite, elle les perdrait.
        [$workspace, $owner] = $this->access->identities($this->mission);
        $ws = (string) $workspace->getId();
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$ws], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5,
            'max_mission_seconds' => 300, 'trace_retention_days' => 1,
            'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->method('reserve')->willReturn('reservation');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));

        $mission = $service->create($workspace, $owner, [
            'model' => 'test',
            'prompt' => 'Première demande',
            'instructions' => 'Réponds toujours en français.',
            'sources' => [],
            'tools' => [],
            'credit_cap' => 5,
            'accept_credit_cap' => true,
        ], 'creation');

        self::assertStringContainsString(
            'Réponds toujours en français.',
            $mission['payload']['configuration']['instructions']
        );

        $mission['status'] = 'failed';
        $mission = $this->store->save($mission);

        $resumed = $service->resume($mission, $workspace, $owner, [
            'prompt' => 'Reprends le travail',
            'confirm_context' => true,
            'sources' => [],
            'connections' => [],
        ], 'reprise');

        self::assertStringContainsString(
            'Réponds toujours en français.',
            $resumed['payload']['configuration']['instructions']
        );
    }

    public function testContinuingAfterAnExhaustedBalanceTakesAFreshSliceOrRefusesPlainly(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $ws = (string) $workspace->getId();
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$ws], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5,
            'max_mission_seconds' => 300, 'trace_retention_days' => 1, 'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->method('reserve')->willReturn('reservation');
        $extensions = [['id' => 'reservation-2', 'amount' => null], null];
        $billing->method('extend')->willReturnCallback(function ($ws, $m, $key, $amount) use (&$extensions) {
            $next = array_shift($extensions); return $next === null ? null : ['id' => $next['id'], 'amount' => $amount]; });
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));

        $mission = $service->create($workspace, $owner, ['model' => 'test', 'prompt' => 'Fais le point.', 'sources' => [], 'tools' => []], 'chat-1', 'chat');
        $slice = (float) $mission['payload']['credit_cap'];
        $mission['status'] = 'waiting_budget'; $mission['payload']['stop_reason'] = 'budget';
        $mission = $this->store->save($mission);
        $input = ['prompt' => 'Fais le point.', 'confirm_context' => true, 'sources' => [], 'connections' => []];

        // Le solde couvre : une tranche de plus, et le travail repart. Aucun montant saisi.
        $resumed = $service->resume($mission, $workspace, $owner, $input, 'continue-1');
        self::assertEquals(2 * $slice, $resumed['payload']['credit_cap']);
        self::assertSame('reservation-2', $resumed['payload']['reservations'][1]['id']);
        self::assertArrayNotHasKey('stop_reason', $resumed['payload']);
        self::assertSame('queued', $resumed['status']);

        // Le solde ne couvre plus : refus lisible, rien de réservé, rien de relancé.
        $resumed['status'] = 'waiting_budget'; $resumed['payload']['stop_reason'] = 'budget'; $resumed['payload']['session_id'] = null;
        $resumed = $this->store->save($resumed);
        try {
            $service->resume($resumed, $workspace, $owner, $input, 'continue-2');
            self::fail('Sans solde, la reprise doit refuser.');
        } catch (MissionException $error) {
            self::assertSame('insufficient_credits', $error->reason);
        }
        self::assertSame('waiting_budget', $this->store->get($resumed['id'])['status']);
    }

    public function testResumingASettledJobDoesNotCountItsGenerationsTwice(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5,
            'max_mission_seconds' => 300, 'trace_retention_days' => 1, 'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->method('reserve')->willReturn('reservation');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));

        $mission = $service->create($workspace, $owner, ['model' => 'test', 'prompt' => 'Monte le film.', 'sources' => [], 'tools' => []], 'chat-2', 'chat');
        // Recette 26/09 : 3 093 facturés, dont 1 002 de générations ; la reprise affichait 4 162 engagés.
        $mission['status'] = 'cancelled'; $mission['payload']['credit_cap'] = 3150.0; $mission['payload']['charged_credits'] = 3092.65;
        $mission['payload']['tool_committed_credits'] = 1002.65; $mission['payload']['current_provider_credits'] = 2090.0;
        $mission = $this->store->save($mission);

        $resumed = $service->resume($mission, $workspace, $owner, ['prompt' => 'Termine.', 'confirm_context' => true, 'sources' => [], 'connections' => []], 'continue-3');

        self::assertEquals(3092.65, $resumed['payload']['charged_base']);
        // Cumulatif sur les tentatives : c'est ainsi que Profile::budget borne le fournisseur.
        self::assertEquals(1002.65, $resumed['payload']['tool_committed_credits']);
        self::assertNull($resumed['payload']['current_provider_credits']);
        self::assertEquals(3092.65, \AgentWork\Application\MissionService::publicView($resumed)['committed_credits']);
        // La tentative close garde sa réflexion : la facturation l'additionne (MissionAttempts::previousCost).
        self::assertEquals(2090.0, (new \AgentWork\Application\MissionAttempts($this->store))->previousCost($resumed));
        // La session suivante : sa réflexion s'ajoute, rien n'est compté deux fois.
        $resumed['payload']['budget_prior_provider_credits'] = 2090.0; $resumed['payload']['current_provider_credits'] = 66.0;
        self::assertEquals(3158.65, \AgentWork\Application\MissionService::committed($resumed['payload']));
    }

    public function testPrivatePreparationDoesNotStartMissionOrReserveCredits(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $service = new \AgentWork\Application\MissionPreparations($this->store, $this->access);
        $result = $service->create($workspace, $owner, ['prompt' => 'Consigne privée', 'sources' => []], 'prepare');
        self::assertSame(['id'], array_keys($result));
        self::assertSame('Consigne privée', $service->read($result['id'], $workspace, $owner)['prompt']);
        self::assertCount(1, $this->store->list('mission', (string) $workspace->getId()));
        self::assertSame([], $this->store->list('run', (string) $workspace->getId()));
        $this->expectExceptionMessage('idempotency_payload_mismatch');
        $service->create($workspace, $owner, ['prompt' => 'Autre contenu', 'sources' => []], 'prepare');
    }
    public function testConfigurationPublicationAndRevisionPreservePublishedVersion(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$this->mission['workspace_id']], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1,
            'models' => ['test' => self::modelFixture()]]);
        $service = new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile);
        // Le cycle brouillon / publier / retirer ne sert plus qu'aux versions
        // qu'un administrateur publie pour tous les espaces.
        $owner->setRole(\User\Domain\ValueObjects\Role::ADMIN);
        $draft = $service->draft($workspace, $owner, ['scope' => 'platform', 'title' => 'Original', 'definition' => ['model' => 'test', 'instructions' => 'Une consigne', 'tools' => [], 'sources' => []]], 'draft');
        $published = $service->transition($draft['id'], $workspace, $owner, 'publish', 'publish');
        self::assertSame('test', $published['payload']['execution_profile']['model']);
        self::assertSame(self::modelFixture(), $published['payload']['execution_profile']['profile']);
        self::assertSame(RuntimeProfile::combination('test', self::modelFixture()), $published['payload']['execution_profile']['combination_fingerprint']);
        self::assertNotEmpty($published['payload']['execution_profile']['components_fingerprint']);
        self::assertSame($published['id'], $service->transition($draft['id'], $workspace, $owner, 'publish', 'publish')['id']);
        self::assertSame('withdrawn', $this->store->get($draft['id'])['status']);
        $input = ['revision' => $published['revision'], 'title' => 'Nouvelle version'];
        $next = $service->revise($published, $workspace, $owner, $input, 'revise');
        self::assertSame($next['id'], $service->revise($published, $workspace, $owner, $input, 'revise')['id']);
        self::assertSame($published, $this->store->get($published['id']));
        self::assertSame($published['id'], $next['payload']['previous_version_id']);
        self::assertSame('draft', $next['status']);
        self::assertTrue($service->visible($workspace, $owner)[0]['can_manage']);
        $this->expectExceptionMessage('idempotency_payload_mismatch');
        $service->transition($draft['id'], $workspace, $owner, 'withdraw', 'publish');
    }

    public function testAPersonalConfigurationHasNoDraftCycleAnyMore(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$this->mission['workspace_id']], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1,
            'models' => ['test' => self::modelFixture()]]);
        $service = new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile);
        $definition = ['model' => 'test', 'instructions' => 'Une consigne', 'tools' => [], 'sources' => []];

        // Enregistrer son assistant publie directement : il n'y a plus de
        // brouillon à préparer, ni de version à retirer.
        $published = $service->publish($workspace, $owner, ['scope' => 'personal', 'title' => 'Mon assistant', 'definition' => $definition], 'direct');
        self::assertSame('published', $published['status']);

        $this->expectExceptionMessage('configuration_publication_forbidden');
        $service->draft($workspace, $owner, ['title' => 'Mon assistant', 'definition' => $definition], 'draft');
    }
    public function testPublishedAssistantDoesNotReplaceExplicitLaunchSources(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$this->mission['workspace_id']], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300,
            'models' => ['test' => self::modelFixture()]]);
        $configurations = new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile);
        $published = $configurations->publish($workspace, $owner, ['definition' => ['model' => 'test', 'sources' => [], 'tools' => []]], 'explicit-source-profile');
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->expects(self::never())->method('reserve');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models, $configurations);
        // This invalid explicit selection must be rejected, not silently replaced
        // by the empty source set from the published assistant.
        $this->expectExceptionMessage('invalid_mission_sources');
        $service->create($workspace, $owner, ['configuration_id' => $published['id'], 'prompt' => 'Review', 'sources' => 'invalid',
            'credit_cap' => 1, 'accept_credit_cap' => true], 'explicit-source-launch');
    }
    public function testLateFinancialEvidenceDoesNotRestoreErasedContext(): void
    {
        $mission = $this->mission; $mission['status'] = 'reconciliation';
        $mission['payload']['charged_credits'] = null; $mission['payload']['cleanup_status'] = 'done';
        $mission['payload']['execution_status'] = 'succeeded'; $mission['payload']['session_id'] = null;
        $mission['payload']['prompt'] = 'Mission archivée'; $mission = $this->store->save($mission);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->expects(self::never())->method('reserve');
        $billing->expects(self::once())->method('settle')->with(self::anything(), self::anything(), 12.0)->willReturn(5.0);
        $service = new \AgentWork\Application\MissionFinancialReconciliation($this->store, $this->access, $billing);
        $result = $service->afterCleanup($mission, 12.0, 'facture-test');
        self::assertSame('succeeded', $result['status']); self::assertSame('settled', $result['payload']['financial_status']);
        self::assertSame('done', $result['payload']['cleanup_status']); self::assertNull($result['payload']['session_id']);
        self::assertSame('Mission archivée', $result['payload']['prompt']); self::assertSame(5.0, $result['payload']['charged_credits']);
        $this->expectExceptionMessage('financial_reconciliation_not_available');
        $service->afterCleanup($result, 12.0, 'facture-test');
    }
    public function testSettledBudgetConsentDoesNotReserveOrRestartWork(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$this->mission['workspace_id']], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->expects(self::never())->method('reserve'); $billing->expects(self::never())->method('settle');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing,
            $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class),
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));
        $mission = $this->mission; $mission['status'] = 'succeeded';
        $mission['payload']['charged_credits'] = 5; $mission['payload']['financial_status'] = 'settled';
        $mission = $this->store->save($mission);
        $input = ['accept_credit_cap' => true, 'additional_credits' => 3];
        $updated = $service->command($mission, $workspace, $owner, 'budget', $input, 'extend');
        $replayed = $service->command($updated, $workspace, $owner, 'budget', $input, 'extend');
        self::assertEquals(8, $replayed['payload']['credit_cap']); self::assertSame('succeeded', $replayed['status']);
        self::assertSame('settled', $replayed['payload']['financial_status']); self::assertSame(5, $replayed['payload']['charged_credits']);
        self::assertCount(1, $this->store->list('command', $mission['workspace_id'], $mission['id']));
    }
    public function testNewProviderAttemptReusesConfirmedWrite(): void
    {
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'created', 'credits' => 2]);
        $r = $this->gateway->call($this->mission, 'write', ['content' => 'one'], 'first-provider-call');
        $op = $this->store->get($r['operation_id']); $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        $first = $this->gateway->call($this->mission, 'write', ['content' => 'one'], 'first-provider-call');
        $m = $this->store->get($this->mission['id']); $m['payload']['attempt_id'] = 'second'; $m['payload']['attempt_number'] = 2; $m = $this->store->save($m);
        $second = $this->gateway->call($m, 'write', ['content' => 'one'], 'new-provider-call');
        self::assertSame($first['operation_id'], $second['operation_id']); self::assertSame('done', $second['status']);
    }
    public function testLostWriteResponseRequiresReconciliationWithoutRetry(): void
    {
        $this->tools->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('connection lost'));
        $r = $this->gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']);
        $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        self::assertSame('reconciliation', $this->gateway->call($this->mission, 'write', [], 'key')['status']);
        self::assertSame('reconciliation', $this->gateway->call($this->mission, 'write', [], 'key')['status']);
    }
    public function testAGenerationTheProviderRefusedFailsPlainlyAndGivesItsCreditsBack(): void
    {
        // 28/09 : un compte de génération à sec figeait le travail en rapprochement.
        $this->tools->expects(self::once())->method('execute')->willThrowException(
            new \Ai\Domain\Exceptions\ApiException('User is locked. Reason: Exhausted balance. Top up your balance at fal.ai/dashboard/billing.'));
        $r = $this->gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']);
        $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        $result = $this->gateway->call($this->mission, 'write', [], 'key');
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('Exhausted balance', $result['reason']);
        self::assertStringNotContainsString('fal.ai', $result['reason']);
        self::assertEquals(0, $this->store->get($this->mission['id'])['payload']['tool_committed_credits']);
    }
    public function testACallRefusedAtValidationNeverAsksAnyoneAndSaysWhy(): void
    {
        $this->tools->method('validate')->willThrowException(new MissionException('work_system_requires_client_folder', 422, 'Cette action ne s’applique qu’à un dossier client.'));
        $this->tools->expects(self::never())->method('execute');
        $result = $this->gateway->call($this->mission, 'write', [], 'key');
        self::assertSame('failed', $result['status']);
        self::assertSame('Cette action ne s’applique qu’à un dossier client.', $result['reason']);
        self::assertSame([], $this->store->list('operation', $this->mission['workspace_id'], $this->mission['id']));
    }
    public function testAWriteRefusedForItsArgumentsFailsWithItsReasonInsteadOfFreezing(): void
    {
        // Rien n'a été écrit : l'agent doit pouvoir corriger, pas attendre un opérateur.
        $this->tools->expects(self::once())->method('execute')->willThrowException(new \InvalidArgumentException('blocks.title must be a non-empty string.'));
        $r = $this->gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']);
        $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        $result = $this->gateway->call($this->mission, 'write', [], 'key');
        self::assertSame('failed', $result['status']);
        self::assertSame('blocks.title must be a non-empty string.', $result['reason']);
        // Rien n'a été exécuté : son estimation ne reste pas engagée dans le plafond (22/09).
        self::assertEquals(0, $this->store->get($this->mission['id'])['payload']['tool_committed_credits']);
    }
    public function testRevocationAfterApprovalBlocksExecution(): void
    {
        $this->tools->expects(self::never())->method('execute');
        $r = $this->gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']); $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        $m = $this->store->get($this->mission['id']); $m['payload']['context_revoked'] = true; $this->store->save($m);
        $this->expectExceptionMessage('mission_not_executing'); $this->gateway->call($this->mission, 'write', [], 'key');
    }
    public function testKnownUsageBlocksToolAdmissionBeforeSideEffect(): void
    {
        $this->tools->expects(self::never())->method('execute');
        $r = $this->gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']); $this->gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        $m = $this->store->get($this->mission['id']); $m['payload']['known_provider_credits'] = 4; $this->store->save($m);
        // Refusée avec sa raison, que l'Agent lit : le travail n'est pas figé (22/09).
        $refused = $this->gateway->call($this->mission, 'write', [], 'key');
        self::assertSame('rejected', $refused['status']);
        self::assertSame('tool_budget_exhausted', $this->store->get($refused['operation_id'])['payload']['error']);
        self::assertStringContainsString('Budget du travail insuffisant', $this->store->get($refused['operation_id'])['payload']['refusal_reason']);
    }
    public function testAnAutomaticBudgetExtendsItselfBeforeAToolIsRefused(): void
    {
        [$workspace] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->expects(self::once())->method('extend')->willReturn(['id' => 'reservation-2', 'amount' => 5.0]);
        $gateway = new OperationGateway($this->store, $this->tools, $this->access, $profile, $billing);
        $m = $this->store->get($this->mission['id']);
        $m['payload'] += ['auto_budget' => true, 'budget_slice' => 5, 'reservations' => [['id' => 'r1', 'amount' => 5]], 'known_provider_credits' => 4];
        $this->store->save($m);

        $r = $gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']); $gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        self::assertSame('done', $gateway->call($this->mission, 'write', [], 'key')['status']);
        $after = $this->store->get($this->mission['id']);
        self::assertEquals(10, $after['payload']['credit_cap']);
        self::assertSame('reservation-2', $after['payload']['reservations'][1]['id']);
    }
    public function testTheAutomaticBudgetExtendsByAsManyTranchesAsAreMissing(): void
    {
        // 30/09 : 22 plans lancés ensemble, une seule tranche ajoutée, l'outil suivant refusé et l'Agent rendait la main sans film.
        [$workspace] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->expects(self::once())->method('extend')->willReturnCallback(fn ($ws, $m, $key, $amount) => ['id' => 'reservation-2', 'amount' => $amount]);
        $gateway = new OperationGateway($this->store, $this->tools, $this->access, $profile, $billing);
        $m = $this->store->get($this->mission['id']);
        $m['payload'] += ['auto_budget' => true, 'budget_slice' => 5, 'reservations' => [['id' => 'r1', 'amount' => 5]], 'known_provider_credits' => 14];
        $this->store->save($m);

        $r = $gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']); $gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        self::assertSame('done', $gateway->call($this->mission, 'write', [], 'key')['status']);
        self::assertGreaterThanOrEqual(15, $this->store->get($this->mission['id'])['payload']['credit_cap']);
    }
    public function testAMandatedBudgetNeverExtendsItself(): void
    {
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class);
        $billing->expects(self::never())->method('extend');
        [$workspace] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $gateway = new OperationGateway($this->store, $this->tools, $this->access, $profile, $billing);
        $r = $gateway->call($this->mission, 'write', [], 'key');
        $op = $this->store->get($r['operation_id']); $gateway->approve($op, $this->mission['owner_id'], $op['payload']['fingerprint'], true);
        $m = $this->store->get($this->mission['id']); $m['payload']['known_provider_credits'] = 4; $this->store->save($m);
        self::assertSame('rejected', $gateway->call($this->mission, 'write', [], 'key')['status']);
    }
    public function testAChatRequestReservesASystemSliceNobodyTyped(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission); $ws = (string) $workspace->getId();
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$ws], 'stage' => 'recette', 'max_concurrent_missions' => 2,
            'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1, 'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class); $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class); $reserved = null;
        $billing->method('reserve')->willReturnCallback(function ($ws, $m, $key, $amount) use (&$reserved) { $reserved = $amount; return 'reservation'; });
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));

        $mission = $service->create($workspace, $owner, ['model' => 'test', 'prompt' => 'Fais le point.', 'sources' => [], 'tools' => [], 'conversation_id' => 'conv-1'], 'chat-1', 'chat');

        self::assertTrue($mission['payload']['auto_budget']);
        self::assertGreaterThan(0, $reserved);
        self::assertEquals($reserved, $mission['payload']['credit_cap']);
        self::assertEquals($reserved, $mission['payload']['budget_slice']);
        // Un plafond fourni reste une limite signée : il exige toujours l'accord.
        $this->expectExceptionMessage('accepted_credit_cap_required');
        $service->create($workspace, $owner, ['model' => 'test', 'prompt' => 'Fais le point.', 'sources' => [], 'tools' => [], 'credit_cap' => 3], 'mandated', 'chat');
    }
    // ---------------------------------------------------- déroulé du travail --

    /** @dataProvider providerItems */
    public function testWhatTheAgentDoesIsReadableAndNotOnlyWhatItSays(array $item, array $expected): void
    {
        self::assertSame($expected, \AgentWork\Application\MissionService::itemView($item));
    }

    /** @return iterable<string,array{array<string,mixed>,array<int,mixed>}> */
    public static function providerItems(): iterable
    {
        yield 'une reponse' => [
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Voici le rapport.']]],
            ['assistant', 'message', "Voici le rapport.\n", ''],
        ];
        // Le fournisseur dit lui-même qu'une phrase est une étape.
        yield 'une etape de reflexion' => [
            ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => 'Je regarde le dossier.']]],
            ['commentary', 'message', "Je regarde le dossier.\n", ''],
        ];
        // Le fournisseur simulé n'envoie pas de `type` : un item qui porte un rôle
        // reste un message.
        yield 'un message sans type declare' => [
            ['role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Fait.']]],
            ['assistant', 'message', "Fait.\n", ''],
        ];
        yield 'une commande réussie' => [
            ['type' => 'command_execution', 'command' => 'pandoc rapport.md', 'output' => 'ok', 'exit_code' => 0],
            ['action', 'command_execution', 'pandoc rapport.md', 'ok'],
        ];
        yield 'une commande en échec porte son code' => [
            ['type' => 'command_execution', 'command' => 'pandoc rapport.md', 'output' => 'file not found', 'exit_code' => 2],
            ['action', 'command_execution', 'pandoc rapport.md', "Code 2\nfile not found"],
        ];
        yield 'une recherche web' => [
            ['type' => 'web_search_call', 'action' => ['query' => 'tarifs 2026']],
            ['action', 'web_search_call', 'tarifs 2026', ''],
        ];
        yield 'un appel mcp' => [
            ['type' => 'mcp_call', 'server_label' => 'avatawork', 'name' => 'read_document', 'output' => '{}'],
            ['action', 'mcp_call', 'avatawork · read_document', '{}'],
        ];
        // Un type qu'on ne sait pas rendre reste muet plutôt qu'inventé.
        yield 'un type inconnu' => [
            ['type' => 'create_subagent_call', 'name' => 'Relecteur'],
            ['', 'create_subagent_call', '', ''],
        ];
    }

    public function testTheReasoningSummaryIsReadableAndTheRawReasoningNeverAsked(): void
    {
        $view = \AgentWork\Application\MissionService::itemView([
            'type' => 'reasoning',
            'summary' => [['type' => 'summary_text', 'text' => 'Je compare les deux versions.'], ['text' => 'Puis je tranche.']],
        ]);

        self::assertSame(['reasoning', 'reasoning', "Je compare les deux versions.\nPuis je tranche.", ''], $view);
    }

    public function testALongCommandOutputIsCutBeforeItReachesTheBrowser(): void
    {
        $view = \AgentWork\Application\MissionService::itemView([
            'type' => 'command_execution', 'command' => str_repeat('a', 500), 'output' => str_repeat('b', 9000),
        ]);

        self::assertSame(300, mb_strlen($view[2]));
        self::assertSame(4000, mb_strlen($view[3]));
    }

    /** 24/09 : une commande en liste faisait tomber l'historique entier (500 « Array to string conversion »). */
    public function testACommandGivenAsAListOrAStructuredOutputStaysReadable(): void
    {
        $view = \AgentWork\Application\MissionService::itemView([
            'type' => 'command_execution', 'command' => ['bash', '-lc', 'ls inputs'], 'output' => ['files' => ['note.md']],
        ]);

        self::assertSame(['action', 'command_execution', 'bash -lc ls inputs', '{"files":["note.md"]}'], $view);
    }

    public function testANoLongerAskMeGrantCoversTheNextCallsAndThePendingOnes(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->method('execute')->willReturn(['output' => 'fait', 'credits' => 2]);
        $mission = $this->missionInMode('manual');

        // Une premiere action attend deja une reponse.
        $pending = $gateway->call($mission, 'write', ['content' => 'un'], 'premiere');
        self::assertSame('approval_required', $pending['status']);

        // Une seconde est autorisee « et ne me demande plus ».
        $second = $gateway->call($mission, 'write', ['content' => 'deux'], 'seconde');
        $operation = $this->store->get($second['operation_id']);
        $gateway->approve($operation, $mission['owner_id'], $operation['payload']['fingerprint'], true, '', true);

        self::assertSame(['write'], $this->store->get($mission['id'])['payload']['preauthorized_tools']);

        // Celle qui attendait, affichée sous les yeux de la personne, est autorisée avec :
        // « toujours » couvrait les suivantes, jamais vues, mais pas elle (recette 26/09 :
        // quatre images demandées d'un coup laissaient trois cartes à cliquer).
        $waiting = $this->store->get($pending['operation_id']);
        self::assertSame('approved', $waiting['status']);
        self::assertSame($mission['owner_id'], $waiting['payload']['approved_by']);

        // Les suivantes passent sans rien demander, et la trace le dit.
        $next = $gateway->call($this->store->get($mission['id']), 'write', ['content' => 'trois'], 'troisieme');
        self::assertSame('done', $next['status']);
        $granted = $this->store->get($next['operation_id']);
        self::assertTrue($granted['payload']['user_preauthorized']);
        self::assertNull($granted['payload']['approved_by']);
    }

    public function testThePersonCanEditAnActionBeforeApprovingIt(): void
    {
        $gateway = $this->gatewayFor(['generate_image' => ['read_only' => false, 'credits' => 0]]);
        $mission = $this->missionInMode('manual');
        $asked = ['prompt' => 'Un livreur à moto', 'params' => ['aspect_ratio' => '9:16', 'duration' => 5], 'images' => ['a', 'b']];
        $pending = $gateway->call($mission, 'generate_image', $asked, 'image-1');
        self::assertSame('approval_required', $pending['status']);

        $operation = $this->store->get($pending['operation_id']);
        // Un champ inconnu, une liste, un mauvais type : rien de tout ça ne passe.
        $gateway->approve($operation, $mission['owner_id'], $operation['payload']['fingerprint'], true, '', false,
            ['prompt' => 'Une livreuse à moto, au coucher du soleil', 'params' => ['duration' => '8', 'aspect_ratio' => 169], 'images' => ['z'], 'model' => 'autre']);

        $ran = null;
        $this->tools->expects(self::once())->method('execute')->willReturnCallback(function ($m, $name, $arguments) use (&$ran) { $ran = $arguments; return ['output' => 'ok', 'credits' => 0]; });
        // L'Agent renvoie sa demande d'origine : c'est la version de la personne qui s'exécute.
        $result = $gateway->call($this->store->get($mission['id']), 'generate_image', $asked, 'image-1');

        self::assertSame('Une livreuse à moto, au coucher du soleil', $ran['prompt']);
        self::assertSame(['aspect_ratio' => '9:16', 'duration' => 8], $ran['params']);
        self::assertSame(['a', 'b'], $ran['images']);
        self::assertArrayNotHasKey('model', $ran);
        self::assertSame($ran, $result['person_edits']['executed_arguments']);
    }

    public function testASandboxCommandCannotBeEditedOnlyAllowedOrRefused(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 0]]);
        $mission = $this->missionInMode('manual');
        $operation = $this->store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'native:1',
            ['name' => 'bash', 'arguments' => ['command' => 'ls'], 'fingerprint' => 'f', 'native_provider' => 'anthropic_managed_agents', 'approved_by' => null], $mission['id'], 'waiting_approval');
        try {
            $gateway->approve($operation, $mission['owner_id'], 'f', true, '', false, ['command' => 'rm -rf /']);
            self::fail('A native command runs at the provider, as asked.');
        } catch (MissionException $error) { self::assertSame('native_tool_cannot_be_edited', $error->reason); }
    }

    public function testARefusalNeverGrantsAnythingForLater(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->expects(self::never())->method('execute');
        $mission = $this->missionInMode('manual');

        $result = $gateway->call($mission, 'write', [], 'refus');
        $operation = $this->store->get($result['operation_id']);
        $gateway->approve($operation, $mission['owner_id'], $operation['payload']['fingerprint'], false, 'Non.', true);

        self::assertSame([], $this->store->get($mission['id'])['payload']['preauthorized_tools'] ?? []);
    }

    public function testARefusalCarriesItsCorrectionBackToTheAgent(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->expects(self::never())->method('execute');
        $mission = $this->missionInMode('manual');

        $waiting = $gateway->call($mission, 'write', [], 'key');
        $operation = $this->store->get($waiting['operation_id']);
        $gateway->approve($operation, $mission['owner_id'], $operation['payload']['fingerprint'], false, '  Utilise le dossier client.  ');

        $replayed = $gateway->call($mission, 'write', [], 'key');

        self::assertSame('rejected', $replayed['status']);
        // The Agent reads who refused, and what to do instead (recette 26/09).
        self::assertSame('La personne a refusé cette action et demande à la place : Utilise le dossier client. Ne la retente pas.', $replayed['reason']);

        // Without a reason, a refusal still says it came from the person, not from the server.
        $bare = $gateway->call($mission, 'write', ['content' => 'sans raison'], 'key-bare');
        $refused = $this->store->get($bare['operation_id']);
        $gateway->approve($refused, $mission['owner_id'], $refused['payload']['fingerprint'], false, '');
        self::assertSame('La personne a refusé cette action. Ne la retente pas.', $this->store->get($bare['operation_id'])['payload']['refusal_reason']);

        // Autoriser ne transporte rien : il n'y a rien à corriger.
        $second = $gateway->call($mission, 'write', ['content' => 'autre'], 'key-2');
        $approved = $this->store->get($second['operation_id']);
        $gateway->approve($approved, $mission['owner_id'], $approved['payload']['fingerprint'], true, 'ignoree');
        self::assertNull($this->store->get($second['operation_id'])['payload']['refusal_reason'] ?? null);
    }

    // ------------------------------------------------------- élicitation ----

    public function testAQuestionWaitsForAnAnswerAndReturnsItToTheAgent(): void
    {
        $gateway = $this->gatewayFor([MissionTools::ELICITATION => MissionTools::elicitation()]);
        $this->tools->expects(self::never())->method('execute');
        $mission = $this->missionInMode('auto');
        $arguments = ['question' => 'Quel format de livrable ?', 'options' => ['Note courte', 'Rapport complet']];

        $asked = $gateway->call($mission, MissionTools::ELICITATION, $arguments, 'question-1');

        // Une question n'est pas une autorisation : son état le dit.
        self::assertSame('answer_required', $asked['status']);
        $operation = $this->store->get($asked['operation_id']);
        self::assertSame('waiting_answer', $operation['status']);
        self::assertNull($operation['payload']['approved_by']);

        $answered = $gateway->answer($operation, $mission['owner_id'], $operation['payload']['fingerprint'], ['Rapport complet']);

        self::assertSame('done', $answered['status']);
        self::assertSame(['selected' => ['Rapport complet'], 'text' => ''], json_decode($answered['payload']['result']['output'], true));

        // Le travail reprend : le prochain passage rend le résultat à l'agent.
        $replayed = $gateway->call($mission, MissionTools::ELICITATION, $arguments, 'question-1');
        self::assertSame('done', $replayed['status']);
        self::assertSame($answered['payload']['result'], $replayed['result']);
    }

    public function testSeveralQuestionsAskedTogetherAreAnsweredInOneGo(): void
    {
        // 26/09 : posées une par une, trois questions coûtaient trois allers-retours de 20 à 30 s.
        $gateway = $this->gatewayFor([MissionTools::ELICITATION => MissionTools::elicitation()]);
        $mission = $this->missionInMode('auto');
        $arguments = ['question' => 'Quel format ?', 'options' => ['Note', 'Rapport'], 'more_questions' => [
            ['question' => 'Quel ton ?', 'options' => ['Sobre', 'Vif']],
            ['question' => 'Quelles sections ?', 'options' => ['Chiffres', 'Risques', 'Suite'], 'multiple' => true],
        ]];
        $asked = $gateway->call($mission, MissionTools::ELICITATION, $arguments, 'grouped');
        $operation = $this->store->get($asked['operation_id']);
        self::assertSame('waiting_answer', $operation['status']);

        // Chaque question garde ses propres réponses possibles.
        try { $gateway->answer($operation, $mission['owner_id'], $operation['payload']['fingerprint'], ['Note'], '', [['selected' => ['Note']], ['selected' => ['Risques']]]); self::fail(); }
        catch (MissionException $error) { self::assertSame('answer_required', $error->reason); }

        $answered = $gateway->answer($operation, $mission['owner_id'], $operation['payload']['fingerprint'], ['Note'], '',
            [['selected' => [], 'text' => 'Pas de préférence'], ['selected' => ['Chiffres', 'Risques']]]);
        self::assertSame(['selected' => ['Note'], 'text' => '', 'more' => [
            ['question' => 'Quel ton ?', 'selected' => [], 'text' => 'Pas de préférence'],
            ['question' => 'Quelles sections ?', 'selected' => ['Chiffres', 'Risques'], 'text' => ''],
        ]], json_decode($answered['payload']['result']['output'], true));

        // Au-delà de trois questions en un appel, le modèle reformule.
        self::assertSame('elicitation_too_many_questions', MissionTools::elicitationRefusal(['question' => 'Q ?', 'options' => ['A', 'B'],
            'more_questions' => array_fill(0, 3, ['question' => 'Q ?', 'options' => ['A', 'B']])]));

        // Un plan joint à la question (29/09) : des étapes chiffrées, rien d'autre.
        $plan = ['steps' => [['title' => 'Images clés', 'model' => 'Nano Banana Pro', 'count' => 6, 'credits' => 990], ['title' => 'Montage', 'credits' => 0]]];
        self::assertNull(MissionTools::elicitationRefusal(['question' => 'Quelle piste ?', 'options' => ['A', 'B'], 'plan' => $plan]));
        self::assertSame('elicitation_plan_invalid', MissionTools::elicitationRefusal(['question' => 'Quelle piste ?', 'options' => ['A', 'B'], 'plan' => ['steps' => [['title' => 'Plans']]]]));
    }

    public function testAnAnswerIsRefusedWhenItWasNeverOffered(): void
    {
        $gateway = $this->gatewayFor([MissionTools::ELICITATION => MissionTools::elicitation()]);
        $mission = $this->missionInMode('auto');
        $asked = $gateway->call($mission, MissionTools::ELICITATION,
            ['question' => 'Quel format ?', 'options' => ['Note', 'Rapport'], 'multiple' => false], 'question-2');
        $operation = $this->store->get($asked['operation_id']);

        try {
            $gateway->answer($operation, $mission['owner_id'], $operation['payload']['fingerprint'], ['Autre chose']);
            self::fail('Une réponse qui n’était pas proposée ne doit pas passer.');
        } catch (MissionException $error) {
            self::assertSame('answer_required', $error->reason);
        }

        try {
            $gateway->answer($operation, $mission['owner_id'], $operation['payload']['fingerprint'], ['Note', 'Rapport']);
            self::fail('Un choix unique n’accepte pas deux réponses.');
        } catch (MissionException $error) {
            self::assertSame('single_answer_expected', $error->reason);
        }

        self::assertSame('waiting_answer', $this->store->get($operation['id'])['status']);
    }

    /** @dataProvider unaskableQuestions */
    public function testAQuestionThatCannotBeAskedIsRefusedInsteadOfShown(array $arguments, string $reason): void
    {
        $gateway = $this->gatewayFor([MissionTools::ELICITATION => MissionTools::elicitation()]);

        $refused = $gateway->call($this->missionInMode('auto'), MissionTools::ELICITATION, $arguments, 'refus');

        self::assertSame('rejected', $refused['status']);
        self::assertSame($reason, $refused['error']);
        // Le modèle l'apprend et reformule : la demande, elle, continue.
        self::assertSame('rejected', $this->store->get($refused['operation_id'])['status']);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function unaskableQuestions(): iterable
    {
        yield 'un mot de passe ne se demande pas' => [
            ['question' => 'Quel est votre mot de passe SharePoint ?', 'options' => ['Le voici', 'Plus tard']],
            'elicitation_secret_forbidden',
        ];
        yield 'une clé non plus, même déguisée en option' => [
            ['question' => 'Comment vous connecter ?', 'options' => ['Avec mon API key', 'Autrement']],
            'elicitation_secret_forbidden',
        ];
        yield 'une question sans réponse proposée' => [
            ['question' => 'Que faire ?', 'options' => ['Une seule']],
            'elicitation_options_invalid',
        ];
        yield 'trop de réponses pour être lisibles' => [
            ['question' => 'Que faire ?', 'options' => ['a', 'b', 'c', 'd', 'e', 'f', 'g']],
            'elicitation_options_invalid',
        ];
        yield 'une question qui n’en est pas une' => [
            ['question' => '   ', 'options' => ['Oui', 'Non']],
            'elicitation_question_invalid',
        ];
    }

    public function testIgnoringPermissionsMeansNeverBeingInterrupted(): void
    {
        // La seule différence entre « Accepter les modifications » et
        // « Ignorer les permissions » : le premier accepte d’être interrompu.
        self::assertTrue(MissionTools::canAsk($this->missionInMode('accept_edits')));
        self::assertTrue(MissionTools::canAsk($this->missionInMode('manual')));
        self::assertFalse(MissionTools::canAsk($this->missionInMode('bypass')));

        // Et si le modèle appelle l'outil quand même, il reçoit un refus : une
        // demande qui ne veut pas être interrompue ne s'immobilise pas non plus.
        $gateway = $this->gatewayFor([MissionTools::ELICITATION => MissionTools::elicitation()]);
        $refused = $gateway->call($this->missionInMode('bypass'), MissionTools::ELICITATION,
            ['question' => 'Quel format ?', 'options' => ['Note', 'Rapport']], 'question-bypass');

        self::assertSame('rejected', $refused['status']);
        self::assertSame('elicitation_not_offered', $refused['error']);

        // Le même appel, dans le mode voisin, pose bien la question.
        $asked = $gateway->call($this->missionInMode('accept_edits'), MissionTools::ELICITATION,
            ['question' => 'Quel format ?', 'options' => ['Note', 'Rapport']], 'question-accept');
        self::assertSame('answer_required', $asked['status']);
    }

    public function testAnAutomatedRequestIsNeverOfferedTheQuestionTool(): void
    {
        $automated = $this->store->create('mission', $this->mission['workspace_id'], $this->mission['owner_id'], 'mission-sans-personne',
            ['sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 100, 'created_by_trigger' => 'trigger-1',
                'configuration' => ['connections' => [], 'tools' => []]], status: 'running');

        self::assertFalse(MissionTools::canAsk($automated));
        self::assertTrue(MissionTools::canAsk($this->missionInMode('auto')));

        // Sans personne devant l'écran, la question n'est pas proposée au
        // modèle : aucune demande ne peut donc rester en attente d'une réponse.
        self::assertSame([], array_filter($this->store->list('operation', $automated['workspace_id'], $automated['id']),
            fn ($op) => $op['status'] === 'waiting_answer'));
    }

    // ------------------------------------------------- modes d'autorisation --

    /** @dataProvider permissiveModes */
    public function testAWriteRunsWithoutApprovalInThePermissiveModes(string $mode): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'created', 'credits' => 2]);

        $result = $gateway->call($this->missionInMode($mode), 'write', [], 'key');

        self::assertSame('done', $result['status']);
        $operation = $this->store->get($result['operation_id']);
        // Le mode supprime la demande d'accord, jamais la trace.
        self::assertNull($operation['payload']['approved_by']);
        self::assertSame($mode, $operation['payload']['authorization_mode']);
        self::assertSame(['output' => 'created', 'credits' => 2], $operation['payload']['result']);
    }

    /** @return iterable<string,array{string}> */
    public static function permissiveModes(): iterable
    {
        yield 'auto' => ['auto'];
        yield 'accepter les modifications' => ['accept_edits'];
        yield 'ignorer les permissions' => ['bypass'];
    }

    public function testTheSameWriteStillWaitsInManualMode(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->expects(self::never())->method('execute');

        $result = $gateway->call($this->missionInMode('manual'), 'write', [], 'key');

        self::assertSame('approval_required', $result['status']);
        self::assertSame('waiting_approval', $this->store->get($result['operation_id'])['status']);
    }

    public function testDecidingForMeIsAReviewNotAFreePass(): void
    {
        $definition = ['write' => ['read_only' => false, 'credits' => 2, 'sensitive' => true, 'label' => 'Envoyer']];
        $mission = $this->missionInMode('auto');

        // La relecture autorise : l'action part, sans réveiller personne.
        $gateway = $this->gatewayFor($definition, $this->reviewer(true, 'Dans le périmètre.'));
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'envoye', 'credits' => 2]);
        $allowed = $gateway->call($mission, 'write', [], 'relue-oui');

        self::assertSame('done', $allowed['status']);
        $operation = $this->store->get($allowed['operation_id']);
        self::assertTrue($operation['payload']['review']['allowed']);
        self::assertNull($operation['payload']['approved_by'], 'personne n’a été réveillé');
        // La relecture est du travail fait pour cette demande : elle se facture.
        self::assertEqualsWithDelta(0.5, (float) $this->store->get($mission['id'])['payload']['review_credits'], 0.0001);

        // La relecture refuse : l'action ne part pas, et le modèle apprend pourquoi.
        $refusing = $this->gatewayFor($definition, $this->reviewer(false, 'Destinataire étranger à la demande.'));
        $refused = $refusing->call($mission, 'write', ['to' => 'ailleurs'], 'relue-non');

        self::assertSame('rejected', $refused['status']);
        self::assertSame('Destinataire étranger à la demande.', $refused['reason']);
        self::assertSame('refused_by_review', $this->store->get($refused['operation_id'])['payload']['error']);
    }

    public function testThreeRefusalsInARowHandTheDecisionBackToThePerson(): void
    {
        $definition = ['write' => ['read_only' => false, 'credits' => 2, 'sensitive' => true]];
        $mission = $this->missionInMode('auto');
        $gateway = $this->gatewayFor($definition, $this->reviewer(false, 'Non.'));
        $this->tools->expects(self::never())->method('execute');

        for ($attempt = 1; $attempt <= MissionApprovalReviewer::MAX_CONSECUTIVE_REFUSALS; $attempt++) {
            self::assertSame('rejected', $gateway->call($mission, 'write', ['n' => $attempt], 'refus-' . $attempt)['status']);
        }

        // Le coupe-circuit : la relecture s'efface, la personne décide.
        $handed = $gateway->call($mission, 'write', ['n' => 'apres'], 'refus-apres');

        self::assertSame('approval_required', $handed['status']);
        self::assertSame('waiting_approval', $this->store->get($handed['operation_id'])['status']);
    }

    public function testAReviewThatCannotBeMadeIsNotAnApproval(): void
    {
        $reviewer = $this->createMock(MissionApprovalReviewerInterface::class);
        $reviewer->method('review')->willReturn(['allowed' => false, 'reason' => 'La relecture n’a pas abouti.', 'credits' => 0.0]);
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2, 'sensitive' => true]], $reviewer);
        $this->tools->expects(self::never())->method('execute');

        $result = $gateway->call($this->missionInMode('auto'), 'write', [], 'panne');

        self::assertSame('rejected', $result['status']);
    }

    public function testWithoutAReviewerDecidingForMeFallsBackToAsking(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2, 'sensitive' => true]]);
        $this->tools->expects(self::never())->method('execute');

        self::assertSame('approval_required', $gateway->call($this->missionInMode('auto'), 'write', [], 'sans-relecteur')['status']);
    }

    private function reviewer(bool $allowed, string $reason): MissionApprovalReviewerInterface
    {
        $reviewer = $this->createMock(MissionApprovalReviewerInterface::class);
        $reviewer->method('review')->willReturn(['allowed' => $allowed, 'reason' => $reason, 'credits' => 0.5]);

        return $reviewer;
    }

    public function testAutoStillAsksForAnActionTheAdministrationMarkedSensitive(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2, 'sensitive' => true]]);
        $this->tools->expects(self::never())->method('execute');

        self::assertSame('approval_required', $gateway->call($this->missionInMode('auto'), 'write', [], 'key')['status']);

        // « Accepter les modifications » ne demande rien, sensible ou non.
        $accepting = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2, 'sensitive' => true]]);
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'sent', 'credits' => 2]);
        self::assertSame('done', $accepting->call($this->missionInMode('accept_edits'), 'write', [], 'key')['status']);
    }

    public function testPlanModeRefusesTheWriteAndKeepsReading(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->expects(self::never())->method('execute');
        $mission = $this->missionInMode('plan');

        $refused = $gateway->call($mission, 'write', [], 'key');

        self::assertSame('rejected', $refused['status']);
        self::assertSame('plan_mode_write_refused', $refused['error']);
        self::assertStringContainsString('Ne réessaie pas', (string) $refused['reason']);
        self::assertSame('rejected', $this->store->get($refused['operation_id'])['status']);

        $reading = $this->gatewayFor(['read' => ['read_only' => true, 'credits' => 1]]);
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'lu', 'credits' => 1]);
        self::assertSame('done', $reading->call($mission, 'read', [], 'lecture')['status']);
    }

    public function testChangingTheModeNeverApprovesWhatIsAlreadyWaiting(): void
    {
        $gateway = $this->gatewayFor(['write' => ['read_only' => false, 'credits' => 2]]);
        $this->tools->expects(self::never())->method('execute');
        $mission = $this->missionInMode('manual');

        $waiting = $gateway->call($mission, 'write', [], 'key');
        self::assertSame('approval_required', $waiting['status']);

        // Le mode est figé sur la demande ; forcer le contraire en base ne doit
        // rien autoriser de ce qui attend déjà une réponse.
        $mission['payload']['authorization_mode'] = 'bypass';
        $mission = $this->store->save($mission);

        $replayed = $gateway->call($mission, 'write', [], 'key');

        self::assertSame('approval_required', $replayed['status']);
        self::assertSame('waiting_approval', $this->store->get($waiting['operation_id'])['status']);
        self::assertSame('manual', $this->store->get($waiting['operation_id'])['payload']['authorization_mode']);
    }

    public function testPlanModeTellsTheModelWhatIsExpectedOfIt(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission); $ws = (string) $workspace->getId();
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$ws], 'stage' => 'recette', 'max_concurrent_missions' => 2,
            'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1, 'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class); $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class); $billing->method('reserve')->willReturn('reservation');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));
        $definition = ['model' => 'test', 'prompt' => 'Range ce dossier.', 'sources' => [], 'tools' => []];

        $planned = $service->create($workspace, $owner, $definition + ['authorization_mode' => 'plan'], 'plan-1', 'chat');
        $working = $service->create($workspace, $owner, $definition, 'auto-1', 'chat');

        // Sans le dire, l'agent tente les écritures, les voit refusées et rend
        // compte d'un échec au lieu d'un plan.
        self::assertStringContainsString('mode plan', $planned['payload']['configuration']['instructions']);
        // Un plan se fait avec la personne : sans cette consigne, l'agent
        // suppose ce qu'il pourrait demander.
        self::assertStringContainsString('interroge la personne', $planned['payload']['configuration']['instructions']);
        self::assertStringNotContainsString('mode plan', $working['payload']['configuration']['instructions']);
    }

    public function testAnUnattendedRequestRefusesAModeThatWouldWaitForever(): void
    {
        [$workspace, $owner] = $this->access->identities($this->mission); $ws = (string) $workspace->getId();
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [$ws], 'stage' => 'recette', 'max_concurrent_missions' => 2,
            'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1, 'models' => ['test' => self::modelFixture()]]);
        $models = $this->createMock(\Shared\Infrastructure\Services\WorkspaceModelAccessService::class); $models->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(\AgentWork\Application\MissionBillingInterface::class); $billing->method('reserve')->willReturn('reservation');
        $service = new \AgentWork\Application\MissionService($this->store, $this->access, $profile, $billing, $models,
            new \AgentWork\Application\MissionConfigurations($this->store, $this->access, $profile));
        $definition = ['model' => 'test', 'prompt' => 'Test', 'sources' => [], 'tools' => [], 'credit_cap' => 5, 'accept_credit_cap' => true];

        // Depuis le chat, tous les modes sont ouverts ; le défaut est le plus
        // prudent, comme chez Codex : on demande avant de modifier.
        self::assertSame('manual', $service->create($workspace, $owner, $definition, 'chat-default', 'chat')['payload']['authorization_mode']);
        self::assertSame('manual', $service->create($workspace, $owner,
            $definition + ['authorization_mode' => 'manual'], 'chat-manual', 'chat')['payload']['authorization_mode']);

        // Sans personne devant l'écran, le défaut n'attend rien et ne pose pas
        // de question.
        self::assertSame('bypass', $service->create($workspace, $owner, $definition, 'auto-1', 'trigger-1')['payload']['authorization_mode']);

        try {
            $service->create($workspace, $owner, $definition + ['authorization_mode' => 'plan'], 'auto-2', 'trigger-1');
            self::fail('Un automatisme ne doit pas accepter un mode qui attend.');
        } catch (MissionException $error) {
            self::assertSame('unattended_mode_forbidden', $error->reason);
        }

        $this->expectExceptionMessage('unsupported_authorization_mode');
        $service->create($workspace, $owner, $definition + ['authorization_mode' => 'yolo'], 'chat-bad', 'chat');
    }

    /** @param array<string,array<string,mixed>> $definitions */
    private function gatewayFor(array $definitions, ?MissionApprovalReviewerInterface $reviewer = null): OperationGateway
    {
        $this->tools = $this->createMock(MissionToolRegistryInterface::class);
        $this->tools->method('definition')->willReturnCallback(
            fn (array $mission, string $name): array => $definitions[$name] ?? throw new MissionException('tool_not_allowed', 403)
        );
        $this->tools->method('approvalContext')->willReturn([]);
        [$workspace] = $this->access->identities($this->mission);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);

        return new OperationGateway($this->store, $this->tools, $this->access, $profile, null, $reviewer);
    }

    private function missionInMode(string $mode): array
    {
        $mission = $this->store->create('mission', $this->mission['workspace_id'], $this->mission['owner_id'], 'mission-' . $mode,
            ['sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 100, 'authorization_mode' => $mode,
                'configuration' => ['connections' => []]], status: 'running');

        return $mission;
    }

    /** Trou n°10: « change with approval » on Pages asks in the chat, and refuses in a routine. */
    public function testAPageChangeWithApprovalAsksInTheChatAndIsRefusedInARoutine(): void
    {
        $tools = $this->createMock(MissionToolRegistryInterface::class);
        // The page tool never asks on its own: the Agent's sheet makes it ask.
        $tools->method('definition')->willReturn(['read_only' => false, 'preauthorized' => true, 'credits' => 0]);
        $tools->expects(self::never())->method('execute');
        $gateway = new OperationGateway($this->store, $tools, $this->access, new RuntimeProfile(['enabled' => true,
            'workspace_ids' => [$this->mission['workspace_id']], 'stage' => 'recette', 'max_concurrent_missions' => 1,
            'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]));
        $launch = function (string $key, string $mode, string $trigger): array {
            return $this->store->create('mission', $this->mission['workspace_id'], $this->mission['owner_id'], $key,
                ['sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 100, 'authorization_mode' => $mode,
                    'created_by_trigger' => $trigger,
                    'configuration' => ['connections' => [], 'portia_access' => ['pages' => 'ask']]], status: 'running');
        };

        $chat = $gateway->call($launch('chat-page', 'auto', 'chat'), MissionTools::PAGE_WRITE, ['blocks' => []], 'k1');
        self::assertSame('approval_required', $chat['status']);

        $routine = $gateway->call($launch('routine-page', 'bypass', 'routine-1'), MissionTools::PAGE_WRITE, ['blocks' => []], 'k2');
        self::assertSame('rejected', $this->store->get($routine['operation_id'])['status']);
        self::assertSame('portia_change_needs_approval', $this->store->get($routine['operation_id'])['payload']['error']);
    }

    /** 27/10: a connected app's action set to « Requires approval » waits for the person, even a read, in every mode. */
    public function testAConnectedActionThePersonWantsToApproveWaitsForThemEvenToRead(): void
    {
        $reviewer = $this->createMock(MissionApprovalReviewerInterface::class);
        $reviewer->expects(self::never())->method(self::anything());
        $gateway = $this->gatewayFor([
            'gmail_read' => ['handler' => 'composio', 'read_only' => true, 'credits' => 0, 'asks' => true],
            'gmail_list' => ['handler' => 'composio', 'read_only' => true, 'credits' => 0, 'asks' => false],
        ], $reviewer);
        $this->tools->expects(self::once())->method('execute')->willReturn(['output' => 'lu', 'credits' => 0]);

        foreach (['manual', 'auto', 'bypass'] as $mode) {
            $asked = $gateway->call($this->missionInMode($mode), 'gmail_read', [], 'read-' . $mode);
            self::assertSame('approval_required', $asked['status'], $mode);
        }
        self::assertSame('done', $gateway->call($this->missionInMode('plain'), 'gmail_list', [], 'list')['status']);
    }

    public function testTheAgentsSheetClosesReadsOrChangesDomainByDomain(): void
    {
        $access = new PortiaAccess(['pages' => 'read', 'media' => 'none', 'documents_scope' => 'folder']);

        self::assertTrue($access->allows(MissionTools::PAGE_READ, []));
        self::assertFalse($access->allows(MissionTools::PAGE_WRITE, []));
        self::assertFalse($access->allows('generate_image', ['handler' => 'generate_image']));
        self::assertTrue($access->allows(MissionTools::DELIVERABLE, []), 'an unset domain stays open');
        self::assertTrue($access->allows('gmail', ['handler' => 'composio']), 'connected apps keep their own rules');
        self::assertFalse($access->searchesWorkspace());
        self::assertTrue((new PortiaAccess(null))->searchesWorkspace());
        self::assertFalse($access->asks(MissionTools::PAGE_READ, []));
    }

    public function testAnotherTenantCannotReadMission(): void
    {
        [$outsider, $other] = Fixtures::userAndWorkspace();
        $this->expectException(MissionException::class); $this->access->assert($this->mission, $other, $outsider);
    }
}
