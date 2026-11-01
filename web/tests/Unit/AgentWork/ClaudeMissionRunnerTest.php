<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMembership, MissionToolRegistryInterface, OperationGateway, MissionRunner, MissionArtifacts, MissionBillingInterface};
use AgentWork\Infrastructure\OpenAi\{AgentsClient, SessionConfiguration};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
final class ClaudeMissionRunnerTest extends TestCase
{
    private MissionStore $store;
    private MissionRunner $runner;
    private array $mission;
    private array $run;
    private array $turns = [];
    private string $sessionStatus = 'idle';
    private int $messages = 0;
    private bool $loseFirstResponse = false;
    private bool $failArtifactExport = false;
    private bool $failCreate = false;
    private ?array $createdSession = null;
    private array $requiredActions = [];
    private array $subagents = [];
    private array $subagentTurns = [];
    private array $items = [];
    private array $extensions = [];
    private array $extensionCalls = [];
    private ?int $sessionBudget = null;
    private array $budgetPosts = [];
    private ?string $stopReason = null;
    private array $outputs = [];
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($this->store, $em, $membership));
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'max_concurrent_workspace_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $tools = $this->createMock(MissionToolRegistryInterface::class); $tools->method('definitions')->willReturn([]);
        $tools->method('definition')->willReturnCallback(fn (...$args) => in_array('ask_user', $args, true)
            ? ['elicitation' => true, 'read_only' => true, 'credits' => 0] : ['read_only' => true, 'credits' => 4]);
        $tools->method('approvalContext')->willReturn([]);
        $tools->method('execute')->willReturn(['output' => 'confirmed', 'credits' => 4]);
        $http = new MockHttpClient(function ($method, $url, $options) {
            $path = parse_url($url, PHP_URL_PATH);
            if (str_ends_with($path, '/threads')) { return new MockResponse(json_encode(['data' => $this->subagents, 'has_more' => false])); }
            if (str_ends_with($path, '/events')) { return new MockResponse(json_encode(['data' => [...array_map(fn ($e) => $e + ['processed_at' => '2026-09-19T12:00:00Z'], $this->items), ['id' => 'idle', 'type' => 'session.status_idle', 'processed_at' => '2026-09-19T12:00:01Z', 'stop_reason' => ['type' => $this->stopReason ?? ($this->failCreate ? 'requires_action' : 'end_turn'), 'event_ids' => $this->requiredActions]]], 'next_page' => null])); }
            if (str_ends_with($path, '/files')) { return new MockResponse(json_encode(['data' => $this->outputs, 'has_more' => false])); }
            if (str_ends_with($path, '/content')) { return new MockResponse('12345'); }
            if ($path === '/v1/sessions/s_1' && $method === 'POST') { $this->budgetPosts[] = json_decode($options['body'], true); return new MockResponse('{"id":"s_1"}'); }
            if ($path === '/v1/sessions/s_1') { return new MockResponse(json_encode(['id' => 's_1', 'status' => $this->sessionStatus,
                'usage' => $this->loseFirstResponse ? null : ['list_cost' => ['amount' => '25', 'currency' => 'USD']]]
                + ($this->sessionBudget === null ? [] : ['budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => (string) $this->sessionBudget, 'currency' => 'USD']]]))); }
            throw new \RuntimeException('Unexpected request ' . $method . ' ' . $url);
        });
        $client = new AgentsClient($http, 'test');
        $billing = $this->createMock(MissionBillingInterface::class); $billing->method('settle')->willReturnCallback(fn ($ws, $m, $cost) => min($cost, $m['payload']['credit_cap']));
        $billing->method('extend')->willReturnCallback(function ($ws, $m, $key, $amount) { $this->extensionCalls[] = [$key, $amount]; $id = array_shift($this->extensions); return $id === null ? null : ['id' => $id, 'amount' => $amount]; });
        $anthropic = new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient($http, 'test');
        $provider = new \AgentWork\Infrastructure\Anthropic\SessionProvider($anthropic);
        $registry = new \AgentWork\Application\Provider\ProviderRegistry(new \AgentWork\Infrastructure\OpenAi\SessionProvider($client), $provider);
        $inputs = new \AgentWork\Application\MissionInputs($access, $this->createMock(\File\Infrastructure\FileService::class), $this->store, $client, providers: $registry);
        $config = new \AgentWork\Infrastructure\Anthropic\SessionConfiguration($profile,
            new \AgentWork\Infrastructure\Anthropic\Resources($this->store, $anthropic), $anthropic,
            new \AgentWork\Application\MissionGatewayToken(), $inputs, $tools);
        $artifacts = new MissionArtifacts($this->store, $access, $em, $this->createMock(PrivateStorageInterface::class), $client, $registry);
        $gateway = new OperationGateway($this->store, $tools, $access, $profile);
        $claude = new \AgentWork\Application\ClaudeMissionRunner($this->store, $profile, $access, $anthropic, $config, $provider,
            new \AgentWork\Infrastructure\Anthropic\Outbox($this->store, $anthropic), $gateway, $artifacts, $billing);
        $this->runner = new MissionRunner($this->store, $access, $profile, $client, new SessionConfiguration($profile, $tools), $gateway, $artifacts, $billing, $claude);
        $this->mission = $this->store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'mission',
            ['prompt' => 'Mission de test', 'sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 100, 'session_id' => 's_1', 'created_by_trigger' => 'manual',
                'charged_credits' => null, 'configuration' => ['model' => 'test', 'connections' => [], 'profile' => ['provider' => 'anthropic_managed_agents', 'credits' => ['credits_per_usd' => 10]]]], status: 'running');
        $this->run = $this->store->create('run', $this->mission['workspace_id'], $this->mission['owner_id'], 'run', [], $this->mission['id'], 'active');
    }
    public function testIdleEndTurnCollectsOutputsBeforeSettlement(): void
    {
        self::assertFalse($this->runner->tick($this->run['id']));
        $m = $this->store->get($this->mission['id']);
        self::assertArrayHasKey('claude_outputs_after', $m['payload'], json_encode($m['payload']));
        self::assertNull($m['payload']['charged_credits']);
        $m['payload']['claude_outputs_after'] = time() - 1; $this->store->save($m);
        self::assertTrue($this->runner->tick($this->run['id']));
        $m = $this->store->get($m['id']);
        self::assertSame('succeeded', $m['status']);
        self::assertSame(2.5, $m['payload']['charged_credits']);
    }
    public function testShotsWithoutAFilmAreRemindedOnceThenTheWorkIsInterrupted(): void
    {
        // t25, 30/09 : 22 plans payés, la main rendue sans montage, et « C'est fait » à l'écran.
        $this->store->create('operation', $this->mission['workspace_id'], $this->mission['owner_id'], 'shot', ['name' => 'generate_video',
            'take' => ['take_id' => 't', 'kind' => 'video', 'status' => 'ready'], 'result' => ['credits' => 0]], $this->mission['id'], 'done');
        $settle = function (): bool {
            $this->runner->tick($this->run['id']);
            $m = $this->store->get($this->mission['id']); $m['payload']['claude_outputs_after'] = time() - 1; $this->store->save($m);
            return $this->runner->tick($this->run['id']);
        };
        self::assertFalse($settle(), 'not finished: it is told once, in its own session');
        $m = $this->store->get($this->mission['id']);
        self::assertSame([true, 'running'], [$m['payload']['delivery_reminded'], $m['status']]);
        $reminder = $this->store->list('command', $m['workspace_id'], $m['id'])[0];
        self::assertStringContainsString('sans remettre le film', $reminder['payload']['text']);
        $reminder['status'] = 'done'; $this->store->save($reminder);
        // It hands back again without a film: interrupted, never « done ».
        self::assertTrue($settle());
        $m = $this->store->get($m['id']);
        self::assertSame(['failed', 'no_deliverable'], [$m['status'], $m['payload']['error']]);
        // Reopened in the same session: the attempt, its session and its cost go on, the time allowance starts again.
        $again = (new \AgentWork\Application\MissionAttempts($this->store))->reopen($m);
        self::assertSame(['queued', 's_1', $m['payload']['attempt_id']], [$again['status'], $again['payload']['session_id'], $again['payload']['attempt_id']]);
        self::assertArrayNotHasKey('error', $again['payload']); self::assertArrayNotHasKey('delivery_reminded', $again['payload']);
        self::assertStringContainsString('read_work', \AgentWork\Application\MissionService::resumeMessage('Brief', 'Plus court', false, true));
        self::assertStringNotContainsString('Brief', \AgentWork\Application\MissionService::resumeMessage('Brief', 'Plus court', true, true));
    }
    public function testAFilmHandedOverUnwatchedGoesBackOnceToBeWatched(): void
    {
        // t14: the film leaves seen; the reminder is said once, then the work ends with the film named as unreviewed.
        $media = (new \ReflectionClass(\AgentWork\Application\MissionMedia::class))->newInstanceWithoutConstructor();
        foreach (['store' => $this->store, 'preparation' => $this->createMock(\Ai\Infrastructure\Services\AudioPreparation::class),
            'viewer' => $this->createMock(\Ai\Infrastructure\Services\Custom\Client::class)] as $property => $value) {
            (new \ReflectionProperty($media, $property))->setValue($media, $value);
        }
        $claude = (new \ReflectionProperty(MissionRunner::class, 'claude'))->getValue($this->runner);
        (new \ReflectionProperty($claude, 'media'))->setValue($claude, $media);
        $this->store->create('artifact', $this->mission['workspace_id'], $this->mission['owner_id'], 'film', ['path' => 'film.mp4', 'kind' => 'video', 'library_item_id' => 'film-1'], $this->mission['id'], 'done');
        $settle = function (): bool {
            $this->runner->tick($this->run['id']);
            $m = $this->store->get($this->mission['id']); $m['payload']['claude_outputs_after'] = time() - 1; $this->store->save($m);
            return $this->runner->tick($this->run['id']);
        };
        self::assertFalse($settle(), 'not finished: the film goes back to be watched');
        $m = $this->store->get($this->mission['id']);
        $reminder = $this->store->list('command', $m['workspace_id'], $m['id'])[0];
        self::assertStringContainsString('review_cut', $reminder['payload']['text']);
        self::assertStringContainsString('film-1', $reminder['payload']['text']);
        $reminder['status'] = 'done'; $this->store->save($reminder);
        // Handed back again unwatched: the film stays delivered, and the work says it was not reviewed.
        self::assertTrue($settle());
        $m = $this->store->get($m['id']);
        self::assertSame(['succeeded', ['film-1']], [$m['status'], $m['payload']['unreviewed_films']]);
    }
    public function testWorkFinishedOnItsOwnStaysSucceededWhenTheLimitPassesDuringCollection(): void
    {
        // 25/09 : fini à 290 s sur 300, la limite passe pendant les 15 s de relevé des fichiers, et le travail livré passait pour annulé.
        $m = $this->mission; $m['payload']['attempt_started_at'] = time() - 290; $this->store->save($m);
        self::assertFalse($this->runner->tick($this->run['id']));
        $m = $this->store->get($this->mission['id']);
        self::assertArrayHasKey('claude_ended_at', $m['payload']);
        $m['payload']['attempt_started_at'] = time() - 400; $m['payload']['claude_outputs_after'] = time() - 1; $this->store->save($m);
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('succeeded', $this->store->get($m['id'])['status']);
    }
    public function testAConnectionWithdrawnWhileOutputsAreCollectedLeavesFinishedWorkSucceeded(): void
    {
        // Recette 27/09 : l'Agent avait tout lu et livré ; coupée pendant les 15 s de relevé, la connexion le faisait passer pour arrêté.
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        \Tests\Support\ConnectorsFixture::allowConnectors($workspace);
        $fixture = new \Tests\Support\ConnectorsFixture($this->createMock(\Mcp\Domain\Repositories\ConnectorRepositoryInterface::class));
        $mcp = $fixture->agents;
        $connection = $fixture->connection($workspace, $user);
        $id = (string) $connection->getId()->getValue();
        // The connection lives in the mission's own workspace and is its owner's.
        (new \ReflectionProperty(\Workspace\Domain\Entities\WorkspaceEntity::class, 'id'))->setValue($workspace, new \Shared\Domain\ValueObjects\Id($this->mission['workspace_id']));
        (new \ReflectionProperty(\User\Domain\Entities\UserEntity::class, 'id'))->setValue($user, new \Shared\Domain\ValueObjects\Id($this->mission['owner_id']));
        $connections = new \AgentWork\Infrastructure\Anthropic\Connections(
            new \AgentWork\Infrastructure\Anthropic\Resources($this->store, new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient(new MockHttpClient(fn () => new MockResponse('{}')), 'test')), $mcp);
        $claude = (new \ReflectionProperty(MissionRunner::class, 'claude'))->getValue($this->runner);
        (new \ReflectionProperty(\AgentWork\Application\ClaudeMissionRunner::class, 'connections'))->setValue($claude, $connections);
        $m = $this->mission; $m['payload']['configuration']['mcp_connections'] = [['id' => $id, 'name' => "L'Agence X"]]; $this->store->save($m);

        self::assertFalse($this->runner->tick($this->run['id']));
        $m = $this->store->get($this->mission['id']);
        self::assertArrayHasKey('claude_ended_at', $m['payload']);
        $connection->setStatus(\Mcp\Domain\ValueObjects\Status::INACTIVE);
        $m['payload']['claude_outputs_after'] = time() - 1; $this->store->save($m);

        self::assertTrue($this->runner->tick($this->run['id']));
        $m = $this->store->get($m['id']);
        self::assertSame('succeeded', $m['status']);
        self::assertEmpty($m['payload']['context_revoked']);
    }
    public function testABudgetTooSmallToOpenASessionWaitsForBudgetInsteadOfLooping(): void
    {
        // Recette t07 (30/09) : une routine à 5 crédits repassait sans fin par « en vérification ».
        $m = $this->mission; unset($m['payload']['session_id']); $m['payload']['credit_cap'] = 0.05; $this->store->save($m);
        self::assertFalse($this->runner->tick($this->run['id']));
        $m = $this->store->get($m['id']);
        self::assertSame('waiting_budget', $m['status'], json_encode($m['payload']['error'] ?? null));
        self::assertEmpty($m['payload']['session_creation_started'] ?? null, 'no session is asked of the provider');
    }
    public function testWorkStillRunningAtTheLimitIsNotMarkedFinished(): void
    {
        $this->sessionStatus = 'running';
        $m = $this->mission; $m['payload']['attempt_started_at'] = time() - 400; $this->store->save($m);
        $this->runner->tick($this->run['id']);
        self::assertArrayNotHasKey('claude_ended_at', $this->store->get($m['id'])['payload']);
    }
    public function testTheClaudeBudgetShrinksByTheGenerationsCommittedSinceTheSessionOpened(): void
    {
        // 23/09 : budget fixé à l'ouverture (plafond entier), puis 35,75 de générations :
        // Claude a pu réfléchir jusqu'à 341 pour un plafond de 300.
        $this->sessionBudget = 1000; // 100 crédits à 10 crédits le dollar, en cents
        $m = $this->mission; $m['payload']['tool_committed_credits'] = 40.0; $this->store->save($m);
        $this->runner->tick($this->run['id']);
        self::assertSame([['budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '580', 'currency' => 'USD']]]], $this->budgetPosts);
        // Déjà ramené : rien de plus.
        $this->sessionBudget = 580; $this->budgetPosts = [];
        $this->runner->tick($this->run['id']);
        self::assertSame([], $this->budgetPosts);
    }
    public function testAFilmWrittenJustBeforeTheCeilingIsDeliveredWhileTheWorkWaitsForBudget(): void
    {
        // 23/09 : le film écrit, le plafond atteint, et rien de livré tant que personne n'arrêtait.
        $this->stopReason = 'budget_reached';
        $this->outputs = [['id' => 'file_film', 'filename' => 'film-final.md', 'size_bytes' => 5, 'downloadable' => true]];
        $this->runner->tick($this->run['id']);
        $m = $this->store->get($this->mission['id']);
        self::assertSame('waiting_budget', $m['status']);
        $artifacts = array_column(array_column(iterator_to_array($this->store->all('artifact', $m['workspace_id'], $m['id']), false), 'payload'), 'path');
        self::assertSame(['film-final.md'], $artifacts);
    }
    public function testARoutineAtItsCeilingWritesUpWhatItFoundInOneLastTurn(): void
    {
        // t07 (06/10) : la Veille dépensait ses 300 crédits en recherches et ne livrait rien, quatre jours sur quatre.
        $this->stopReason = 'budget_reached';
        $m = $this->mission; $m['payload']['created_by_trigger'] = 'trigger-veille'; $this->store->save($m);
        $this->runner->tick($this->run['id']);
        $m = $this->store->get($this->mission['id']);
        self::assertSame('running', $m['status']);
        self::assertTrue($m['payload']['final_turn']);
        // 25 ¢ consumed: 20 ¢ more for the write-up, and that allowance is not narrowed back afterwards.
        self::assertContains(['budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '45', 'currency' => 'USD']]], $this->budgetPosts);

        // A second ceiling is the end, as before.
        $this->budgetPosts = [];
        $this->runner->tick($this->run['id']);
        self::assertSame('waiting_budget', $this->store->get($this->mission['id'])['status']);
        self::assertSame([], $this->budgetPosts);
    }
    public function testABurstOfGenerationsExtendsTheAutomaticBudgetByAsManyTranchesAsItEngaged(): void
    {
        // 30/09 : 16 plans lancés ensemble engageaient six tranches, une seule était ajoutée, et le travail s'arrêtait « budget atteint ».
        $this->stopReason = 'budget_reached'; $this->sessionBudget = 10;
        $m = $this->mission; $m['payload']['auto_budget'] = true; $m['payload']['budget_slice'] = 10.0; $m['payload']['credit_cap'] = 10.0;
        $m['payload']['tool_committed_credits'] = 45.0; $this->store->save($m);
        $this->runner->tick($this->run['id']);
        $m = $this->store->get($this->mission['id']);
        self::assertGreaterThanOrEqual(50.0, $m['payload']['credit_cap']);
        self::assertSame('running', $m['status']);
    }
    public function testAWorkWaitingForBudgetGivesItsPlaceBackAndTakesItAgainToResume(): void
    {
        // 25/09 : « en attente de budget » depuis 06:59, la seule place prise, un autre travail restait en file.
        $this->stopReason = 'budget_reached'; $this->sessionBudget = 1000;
        self::assertTrue($this->store->sessionSlot($this->mission, 1));
        $this->runner->tick($this->run['id']);
        self::assertSame('waiting_budget', $this->store->get($this->mission['id'])['status']);
        $other = $this->store->create('mission', $this->mission['workspace_id'], $this->mission['owner_id'], 'other', [], status: 'queued');
        self::assertTrue($this->store->sessionSlot($other, 1));
        // Du budget ajouté pendant que l'autre travaille : la session attend sa place.
        $m = $this->store->get($this->mission['id']); $m['payload']['credit_cap'] = 200; $this->store->save($m);
        // Only a relaunch counts here: the earlier tick may have narrowed the remote ceiling.
        $this->budgetPosts = [];
        $this->runner->tick($this->run['id']);
        self::assertSame([], $this->budgetPosts);
        $this->store->releaseSessionSlot($other);
        $this->runner->tick($this->run['id']);
        // Relaunched above the old ceiling once the place is free.
        self::assertGreaterThan(1000, max(array_map(fn ($post) => (int) ($post['budget']['max_list_cost']['amount'] ?? 0), $this->budgetPosts)));
        self::assertSame('running', $this->store->get($this->mission['id'])['status']);
        self::assertFalse($this->store->sessionSlot($other, 1));
    }
    public function testMissingUsageNeverSettlesAtZero(): void
    {
        $this->loseFirstResponse = true;
        $m = $this->mission; $m['payload']['claude_outputs_after'] = time() - 1; $this->store->save($m);
        self::assertFalse($this->runner->tick($this->run['id']));
        $m = $this->store->get($m['id']);
        self::assertSame('usage_pending', $m['payload']['error']);
        self::assertNull($m['payload']['charged_credits']);
    }
    public function testNativeConfirmationIsVisibleAndNotExecuted(): void
    {
        $this->failCreate = true; $this->requiredActions = ['event_native'];
        $this->items = [['id' => 'event_native', 'type' => 'agent.tool_use', 'name' => 'bash', 'input' => ['command' => 'echo test'], 'evaluated_permission' => 'ask']];
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('waiting_approval', $this->store->get($this->mission['id'])['status']);
        $ops = $this->store->list('operation', $this->mission['workspace_id'], $this->mission['id']);
        self::assertCount(1, $ops); self::assertSame('waiting_approval', $ops[0]['status']);
        self::assertNull($ops[0]['payload']['result']);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertCount(1, $this->store->list('operation', $this->mission['workspace_id'], $this->mission['id']));
    }
    public function testAQuestionFromAClaudeAgentWaitsForTheAnswerNotForAnApproval(): void
    {
        // 26/09 : ask_user passait pour « a besoin de votre accord » sous une carte de questions.
        $this->failCreate = true; $this->requiredActions = ['event_question'];
        $this->items = [['id' => 'event_question', 'type' => 'agent.custom_tool_use', 'name' => 'ask_user',
            'input' => ['question' => 'Je confirme ?', 'options' => ['Oui', 'Non']]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('waiting_user', $this->store->get($this->mission['id'])['status']);
    }
    public function testChildCompletionCannotFinishTheCoordinator(): void
    {
        $this->sessionStatus = 'running';
        $this->subagents = [['id' => 'thread_primary', 'parent_thread_id' => null, 'agent' => ['name' => 'Coordinator'], 'status' => 'running'],
            ['id' => 'thread_child', 'parent_thread_id' => 'thread_primary', 'agent' => ['name' => 'Research'], 'status' => 'idle']];
        $m = $this->mission; $m['payload']['configuration']['profile']['anthropic']['agents'] = [['type' => 'self']]; $this->store->save($m);
        self::assertFalse($this->runner->tick($this->run['id']));
        $m = $this->store->get($m['id']); self::assertSame('running', $m['status']); self::assertNull($m['payload']['charged_credits']);
        self::assertSame(['Research'], array_column(array_column($this->store->list('subagent', $m['workspace_id'], $m['id']), 'payload'), 'name'));
    }
}
