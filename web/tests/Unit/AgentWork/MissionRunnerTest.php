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
final class MissionRunnerTest extends TestCase
{
    private MissionStore $store;
    private MissionRunner $runner;
    private array $mission;
    private array $run;
    private array $turns = [];
    private int $messages = 0;
    private bool $loseFirstResponse = false;
    private bool $failArtifactExport = false;
    private bool $failCreate = false;
    private bool $resetCreate = false;
    private int $createFailureCode = 503;
    private ?array $createdSession = null;
    private array $requiredActions = [];
    private array $subagents = [];
    private array $subagentTurns = [];
    private array $items = [];
    private array $extensions = [];
    private array $extensionCalls = [];
    private int $cancels = 0;
    private array $deleted = [];
    private ?\Closure $onCancel = null;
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
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $tools = $this->createMock(MissionToolRegistryInterface::class); $tools->method('definitions')->willReturn([]);
        $tools->method('definition')->willReturn(['read_only' => true, 'credits' => 4]);
        $tools->method('approvalContext')->willReturn([]);
        $tools->method('execute')->willReturn(['output' => 'confirmed', 'credits' => 4]);
        $http = new MockHttpClient(function ($method, $url, $options) {
            $path = parse_url($url, PHP_URL_PATH);
            if ($method === 'DELETE') { $this->deleted[] = $path; return new MockResponse('', ['http_code' => 204]); }
            if ($method === 'GET' && str_ends_with($path, '/agents/sessions')) { return new MockResponse('{"data":[]}'); }
            if ($method === 'POST' && str_ends_with($path, '/sessions') && $this->failCreate) { $this->failCreate = false; return $this->resetCreate ? new MockResponse('', ['error' => 'Recv failure: Connection was reset']) : new MockResponse('', ['http_code' => $this->createFailureCode]); }
            if ($method === 'POST' && str_ends_with($path, '/sessions')) {
                $this->createdSession = json_decode($options['body'], true);
                $this->turns = [['id' => 't_initial', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
                return new MockResponse('{"id":"s_1","status":"idle"}');
            }
            if ($method === 'POST' && str_ends_with($path, '/events')) {
                $body = json_decode($options['body'], true);
                if ($body['events'][0]['type'] === 'agent.session.input.cancel') { ++$this->cancels; if ($this->onCancel) { ($this->onCancel)(); $this->onCancel = null; } }
                if ($body['events'][0]['type'] === 'agent.session.input.message') {
                    ++$this->messages;
                    $this->turns = [['id' => 't_new', 'status' => 'completed', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]];
                    if ($this->loseFirstResponse && $this->messages === 1) { return new MockResponse('', ['http_code' => 503]); }
                }
                return new MockResponse('', ['http_code' => 204]);
            }
            if (preg_match('~/subagents/[^/]+/turns$~', $path)) { return new MockResponse(json_encode(['data' => $this->subagentTurns])); }
            if (str_ends_with($path, '/subagents')) { return new MockResponse(json_encode(['data' => $this->subagents])); }
            if (str_ends_with($path, '/turns')) { return new MockResponse(json_encode(['data' => $this->turns])); }
            if (str_ends_with($path, '/artifacts') && $this->failArtifactExport) { return new MockResponse('', ['http_code' => 503]); }
            if (str_ends_with($path, '/items')) { return new MockResponse(json_encode(['data' => $this->items])); }
            if (str_ends_with($path, '/artifacts')) { return new MockResponse('{"data":[]}'); }
            return new MockResponse(json_encode(['id' => 's_1', 'status' => 'idle', 'required_actions' => $this->requiredActions]));
        });
        $client = new AgentsClient($http, 'test');
        $billing = $this->createMock(MissionBillingInterface::class); $billing->method('settle')->willReturnCallback(fn ($ws, $m, $cost) => min($cost, $m['payload']['credit_cap']));
        $billing->method('extend')->willReturnCallback(function ($ws, $m, $key, $amount) { $this->extensionCalls[] = [$key, $amount]; $id = array_shift($this->extensions); return $id === null ? null : ['id' => $id, 'amount' => $amount]; });
        $this->runner = new MissionRunner($this->store, $access, $profile, $client, new SessionConfiguration($profile, $tools),
            new OperationGateway($this->store, $tools, $access, $profile),
            new MissionArtifacts($this->store, $access, $em, $this->createMock(PrivateStorageInterface::class), $client), $billing);
        $this->mission = $this->store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'mission',
            ['prompt' => 'Mission de test', 'sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 100, 'session_id' => 's_1', 'created_by_trigger' => 'manual',
                'charged_credits' => null, 'configuration' => ['model' => 'test', 'connections' => [], 'profile' => ['credits' => ['input' => 1, 'cached_input' => 0, 'output' => 1]]]], status: 'running');
        $this->run = $this->store->create('run', $this->mission['workspace_id'], $this->mission['owner_id'], 'run', [], $this->mission['id'], 'active');
    }
    public function testAFinishedMissionClosesItsSessionSoTheSandboxStops(): void
    {
        // 16-17/09 : ~$76 de conteneurs 4 Go, chaque session gardée ouverte une heure
        // après le dernier tour. Une demande finie supprime sa session.
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('succeeded', $this->store->get($this->mission['id'])['status']);
        self::assertSame(['/v1/agents/sessions/s_1'], $this->deleted);
        // Une reprise ne bute pas sur la session supprimée : elle ne tourne plus.
        $gone = new AgentsClient(new MockHttpClient(fn () => new MockResponse('{"error":{"message":"not found"}}', ['http_code' => 404])), 'test');
        self::assertTrue((new \AgentWork\Infrastructure\OpenAi\SessionProvider($gone))->stopped('s_1'));
    }
    public function testIdleSessionWithoutCompletedTurnIsNotSuccess(): void
    {
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('running', $this->store->get($this->mission['id'])['status']);
    }
    public function testAStoppedMissionLeavesNoOrderPending(): void
    {
        // Vu le 17/09 : chaque arrêt restait « en attente », et un message envoyé
        // juste avant l'arrêt aussi, sans jamais avoir été transmis.
        $ws = $this->mission['workspace_id']; $owner = $this->mission['owner_id'];
        $cancel = $this->store->create('command', $ws, $owner, 'stop', ['type' => 'cancel', 'input' => []], $this->mission['id']);
        $late = $this->store->create('command', $ws, $owner, 'late', ['type' => 'message', 'text' => 'Encore une chose'], $this->mission['id']);
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('cancelled', $this->store->get($this->mission['id'])['status']);
        self::assertSame('done', $this->store->get($cancel['id'])['status']);
        self::assertSame('rejected', $this->store->get($late['id'])['status']);
        self::assertSame(0, $this->messages);
        $sessions = iterator_to_array($this->store->all('provider_session', 'provider', $this->mission['id']), false);
        self::assertSame(['idle'], array_column($sessions, 'status'));
    }
    public function testAFinishedTurnIsLeftToCloseInsteadOfBeingCancelled(): void
    {
        // Vu le 22/09 : le fournisseur garde le tour ouvert des minutes après la
        // réponse finale ; l'annuler à la limite de durée perdait livrables et coût.
        $mission = $this->mission; $mission['payload']['attempt_started_at'] = time() - 400; $this->store->save($mission);
        $this->turns = [['id' => 't_1', 'status' => 'in_progress']];
        $this->items = [['id' => 'i_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'phase' => 'final_answer', 'turn_id' => 't_1',
            'content' => [['type' => 'output_text', 'text' => 'Rapport déposé.']]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        $after = $this->store->get($mission['id']);
        self::assertSame(0, $this->cancels);
        self::assertSame('running', $after['status']);
        self::assertArrayHasKey('finishing_since', $after['payload']);

        // Une demande d'arrêt, elle, l'interrompt toujours.
        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'stop-finishing', ['type' => 'cancel', 'input' => []], $mission['id']);
        $this->runner->tick($this->run['id']);
        self::assertSame(1, $this->cancels);
    }
    public function testAFinishedTurnStillOpenAfterTheGraceEndsAsDoneWork(): void
    {
        // Le bac à sable hébergé ne clôt pas le tour : passé le délai de grâce, on
        // arrête le compteur ; le travail rendu reste une demande réussie.
        $mission = $this->mission; $mission['payload']['finishing_since'] = time() - 400; $mission['payload']['finishing_turn'] = 't_1';
        $this->store->save($mission);
        // Le rapport annoncé a bien été déposé.
        $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], 'deposited', ['path' => 'rapport.md'], $mission['id'], 'done');
        $this->turns = [['id' => 't_1', 'status' => 'in_progress']];
        $this->items = [['id' => 'i_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'phase' => 'final_answer', 'turn_id' => 't_1',
            'content' => [['type' => 'output_text', 'text' => 'Rapport déposé.']]]];
        $this->runner->tick($this->run['id']);
        self::assertSame(1, $this->cancels);

        $this->turns = [['id' => 't_1', 'status' => 'cancelled']];
        $this->runner->tick($this->run['id']);
        self::assertSame('succeeded', $this->store->get($mission['id'])['payload']['execution_status']);
    }
    public function testAnAnnouncedFileThatWasNeverDepositedIsAskedForOnce(): void
    {
        // Vu le 22/09 : l'agent écrivait son rapport dans /workspace et annonçait
        // un fichier que personne ne recevrait.
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
        $this->items = [['id' => 'i_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'phase' => 'final_answer', 'turn_id' => 't_1',
            'content' => [['type' => 'output_text', 'text' => 'Le rapport est prêt : /workspace/rapport.md']]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        // Une relance par demande : la clé porte l'identifiant (elle était unique pour tout l'espace).
        self::assertNotNull($this->store->byKey('command', $this->mission['workspace_id'], 'deposit-nudge:' . $this->mission['id']));
        $this->runner->tick($this->run['id']);
        self::assertSame(1, $this->messages, 'La demande de dépôt part dans la session.');

        // Une seule relance : la même réponse ne relance plus, la demande se termine.
        $this->runner->tick($this->run['id']);
        $this->runner->tick($this->run['id']);
        self::assertSame(1, $this->messages);
        self::assertSame('succeeded', $this->store->get($this->mission['id'])['payload']['execution_status']);
    }
    public function testTheSandboxClockStopsWhenTheTurnCloses(): void
    {
        // Vu le 22/09 : une demande finie comptait le bac à sable jusqu'à « maintenant »,
        // sa facture grossissait à chaque passage.
        $mission = $this->mission; $mission['payload']['attempt_started_at'] = time() - 3600;
        $mission['payload']['configuration']['profile'] = ['environment' => ['type' => 'openai_hosted'], 'credits' => ['input' => 1, 'cached_input' => 0, 'output' => 1, 'sandbox' => 1, 'web_search' => 0]];
        $this->store->save($mission);
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'completed_at' => time() - 3600 + 420, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
        $this->runner->tick($this->run['id']);
        self::assertSame(7, $this->store->get($mission['id'])['payload']['native_measure']['sandbox_minutes']);
    }
    public function testTimeSpentWaitingForThePersonDoesNotCountTowardsTheLimit(): void
    {
        // Limite de 300 s : 400 s écoulées dont 250 à attendre un accord, la demande continue.
        $mission = $this->mission;
        $mission['payload']['attempt_started_at'] = time() - 400;
        $mission['payload']['waiting_since'] = time() - 250;
        $this->store->save($mission);
        self::assertSame(150, MissionRunner::activeSeconds($this->store->get($mission['id'])));
        self::assertFalse($this->runner->tick($this->run['id']));
        $after = $this->store->get($mission['id']);
        self::assertSame('running', $after['status']);
        self::assertArrayNotHasKey('waiting_since', $after['payload']);
        self::assertGreaterThanOrEqual(250, $after['payload']['waited_seconds']);
        // Sans attente, les mêmes 400 s dépassent la limite.
        $plain = $this->mission; $plain['payload']['attempt_started_at'] = time() - 400;
        self::assertGreaterThan(300, MissionRunner::activeSeconds($plain));
    }
    public function testTimeInTheQueueDoesNotCountTowardsTheLimit(): void
    {
        // Le 25/09 : 5 min dans la file derrière une autre demande, puis le travail fini passait pour annulé.
        $queued = $this->mission; $queued['created_at'] = time() - 3600;
        $queued['payload']['session_creation_started'] = false; $queued['payload']['session_id'] = null; unset($queued['payload']['attempt_started_at']);
        self::assertSame(0, MissionRunner::activeSeconds($queued));
    }
    public function testAPrecisionFoldedIntoTheRunningTurnDoesNotKeepTheMissionRunningForever(): void
    {
        // 26/09 : précision envoyée avant le premier tour ; le fournisseur l'a fondue dans ce
        // tour, aucun autre n'est venu et la demande restait « en cours » en tenant la place.
        $mission = $this->mission;
        $mission['payload']['awaiting_turn_after'] = 't_1';
        $mission['payload']['awaiting_since'] = time() - 120;
        $this->store->save($mission);
        // Clos il y a 5 s : un tour en file pourrait encore paraître, on attend.
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'completed_at' => time() - 5, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('running', $this->store->get($mission['id'])['status']);
        // Clos après l'envoi, et rien depuis 30 s : la précision a eu sa réponse.
        $this->turns[0]['completed_at'] = time() - 30;
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('succeeded', $this->store->get($mission['id'])['status']);
    }
    public function testATurnWaitingOnAToolIsNotWaitingOnThePerson(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'waiting', 'usage' => null]];
        $mission = $this->mission; $mission['payload']['awaiting_turn_after'] = null; $this->store->save($mission);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('running', $this->store->get($this->mission['id'])['status']);
    }
    public function testASessionCreationCutByTheNetworkNeverStartsASecondPaidSession(): void
    {
        $this->resetCreate = true;
        $this->assertAmbiguousCreationDoesNotRetry();
    }
    public function testAProvider503NeverStartsASecondPaidSession(): void
    {
        $this->assertAmbiguousCreationDoesNotRetry();
    }
    private function assertAmbiguousCreationDoesNotRetry(): void
    {
        $mission = $this->mission; $mission['payload']['session_id'] = null; $mission['payload']['session_creation_started'] = false;
        $mission['payload']['configuration'] += ['instructions' => '', 'sources' => [], 'tools' => []];
        $this->store->save($mission);
        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'initial', ['type' => 'message', 'text' => 'Premier message'], $mission['id']);
        $this->failCreate = true;
        self::assertFalse($this->runner->tick($this->run['id']));
        $failed = $this->store->get($mission['id']);
        self::assertSame('reconciliation', $failed['status']);
        self::assertArrayHasKey('session_creation_failed_at', $failed['payload']);
        self::assertFalse($failed['payload']['session_creation_refused']);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertTrue($this->store->get($mission['id'])['payload']['session_creation_started']);
        $failed = $this->store->get($mission['id']); $failed['payload']['session_creation_failed_at'] = time() - 31; $this->store->save($failed);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertNull($this->createdSession);
        self::assertNull($this->store->get($mission['id'])['payload']['session_id']);
        $uncertain = $this->store->get($mission['id']);
        $uncertain['payload']['cancel_requested'] = true;
        $this->store->save($uncertain);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('reconciliation', $this->store->get($mission['id'])['status']);
    }
    public function testAConfirmed429RefusalCanRetryAfterReconciliation(): void
    {
        $this->createFailureCode = 429;
        $mission = $this->mission; $mission['payload']['session_id'] = null; $mission['payload']['session_creation_started'] = false;
        $mission['payload']['configuration'] += ['instructions' => '', 'sources' => [], 'tools' => []];
        $this->store->save($mission);
        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'initial', ['type' => 'message', 'text' => 'Premier message'], $mission['id']);
        $this->failCreate = true;
        self::assertFalse($this->runner->tick($this->run['id']));
        $failed = $this->store->get($mission['id']);
        self::assertTrue($failed['payload']['session_creation_refused']);
        $failed['payload']['session_creation_failed_at'] = time() - 31; $this->store->save($failed);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('s_1', $this->store->get($mission['id'])['payload']['session_id']);
    }
    public function testInitialInputIsIncludedAtCreationWithoutDuplicateFollowup(): void
    {
        $mission = $this->mission; $mission['payload']['session_id'] = null; $mission['payload']['session_creation_started'] = false;
        $mission['payload']['configuration'] += ['instructions' => '', 'sources' => [], 'tools' => []];
        $this->store->save($mission);
        $command = $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'initial', ['type' => 'message', 'text' => 'Premier message'], $mission['id']);
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('Premier message', $this->createdSession['input'][0]['content'][0]['text']);
        self::assertSame('done', $this->store->get($command['id'])['status']);
        self::assertSame(0, $this->messages);
    }
    public function testHostedInputPathsAreExposedAndSettledUsageClearsTransientError(): void
    {
        $mission = $this->mission;
        $mission['payload']['session_id'] = null;
        $mission['payload']['session_creation_started'] = false;
        $mission['payload']['error'] = 'usage_pending';
        $mission['payload']['configuration'] += ['instructions' => '', 'sources' => [], 'tools' => []];
        $mission['payload']['configuration']['profile']['environment'] = ['type' => 'openai_hosted',
            'files' => [['type' => 'inline', 'path' => '/workspace/inputs/0-notes.txt', 'data' => base64_encode('notes')]]];
        $this->store->save($mission);
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertStringContainsString('/workspace/inputs/0-notes.txt', $this->createdSession['agent']['instructions']);
        self::assertArrayNotHasKey('error', $this->store->get($mission['id'])['payload']);
    }
    public function testLostInputAcknowledgementKeepsOriginalTurnBaselineOnRetry(): void
    {
        $this->loseFirstResponse = true;
        $this->store->create('command', $this->mission['workspace_id'], $this->mission['owner_id'], 'command', ['type' => 'message', 'text' => 'work'], $this->mission['id']);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame('succeeded', $this->store->get($this->mission['id'])['status']);
        self::assertSame(2, $this->messages, 'Same provider idempotency key is resubmitted after an uncertain acknowledgement.');
    }
    public function testExportFailurePreventsPrematureSuccessAndCanResume(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $this->failArtifactExport = true;
        self::assertFalse($this->runner->tick($this->run['id']));
        $failed = $this->store->get($this->mission['id']);
        self::assertSame('reconciliation', $failed['status']);
        self::assertNotEmpty($failed['payload']['error_detail'] ?? null, 'La cause de la panne est gardée pour l’exploitation.');
        $this->failArtifactExport = false;
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertArrayNotHasKey('error', $this->store->get($this->mission['id'])['payload']);
        self::assertArrayNotHasKey('error_detail', $this->store->get($this->mission['id'])['payload']);
    }
    public function testMissingUsageNeverSettlesAsFree(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'completed']];
        self::assertFalse($this->runner->tick($this->run['id']));
        $mission = $this->store->get($this->mission['id']);
        self::assertSame('reconciliation', $mission['status']); self::assertNull($mission['payload']['charged_credits']);
    }
    public function testToolCompletedDuringFinalPassIsIncludedInSettlement(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $this->requiredActions = [['type' => 'function_call', 'name' => 'read', 'arguments' => [], 'turn_id' => 't_1', 'call_id' => 'call_1']];
        self::assertTrue($this->runner->tick($this->run['id']));
        $mission = $this->store->get($this->mission['id']);
        self::assertSame(7.0, (float) $mission['payload']['charged_credits']);
        self::assertSame(7.0, (float) $mission['payload']['observed_credits']);
        self::assertCount(1, $this->store->list('operation', $mission['workspace_id'], $mission['id']));
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame(7.0, (float) $this->store->get($mission['id'])['payload']['charged_credits']);
    }
    public function testOperationWithoutCostEvidenceCannotSettleAsFree(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $operation = $this->store->create('operation', $this->mission['workspace_id'], $this->mission['owner_id'], 'unknown-cost', ['result' => ['output' => 'done']], $this->mission['id'], 'done');
        self::assertFalse($this->runner->tick($this->run['id']));
        $mission = $this->store->get($this->mission['id']);
        self::assertNull($mission['payload']['charged_credits']);
        self::assertSame('reconciliation', $mission['payload']['financial_status']);
        $operation['payload']['result']['credits'] = 2;
        $this->store->save($operation);
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame(5.0, (float) $this->store->get($mission['id'])['payload']['charged_credits']);
    }
    public function testAFunctionCallRefusedByTheProviderIsCounted(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $this->items = [
            ['id' => 'fc_1', 'turn_id' => 't_1', 'type' => 'function_call', 'call_id' => 'call_1', 'name' => 'fill_work_folder', 'status' => 'failed'],
            ['id' => 'fco_1', 'turn_id' => 't_1', 'type' => 'function_call_output', 'call_id' => 'call_1', 'status' => 'failed',
                'error' => 'tool call error: tool call failed for `managed-agents-functions/fill_work_folder` … The managed agent session has no active turn'],
            ['id' => 'fco_2', 'turn_id' => 't_1', 'type' => 'function_call_output', 'call_id' => 'call_2', 'status' => 'completed', 'error' => null],
        ];
        // Le tour perdu n'est pas une fin : l'agent est relancé dans un nouveau tour.
        self::assertFalse($this->runner->tick($this->run['id']));
        $mission = $this->store->get($this->mission['id']);
        self::assertSame(1, $mission['payload']['provider_tool_failures']);
        self::assertSame(1, $mission['payload']['provider_tool_retries']);
        $retry = $this->store->byKey('command', $mission['workspace_id'], 'provider-retry:1');
        self::assertStringContainsString('fill_work_folder', $retry['payload']['text']);
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame(1, $this->messages);
        // Le même échec déjà relancé ne relance pas une seconde fois.
        $this->turns = [['id' => 't_new', 'status' => 'completed', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]];
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame(1, $this->messages);
    }
    public function testAToolCallThatFailedWithoutResultDoesNotBlockSettlement(): void
    {
        // Vu le 17/09 : une lecture refusée et une écriture invalide laissaient la
        // demande en « usage_pending » indéfiniment.
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $this->store->create('operation', $this->mission['workspace_id'], $this->mission['owner_id'], 'refused-read', ['result' => null, 'error' => 'source_requires_specialized_reader'], $this->mission['id'], 'failed');
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame(3.0, (float) $this->store->get($this->mission['id'])['payload']['charged_credits']);
    }

    public function testAnAutomaticBudgetExtendsItselfWhileTheBalanceCovers(): void
    {
        $mission = $this->mission; $mission['payload'] += ['auto_budget' => true, 'budget_slice' => 10, 'reservations' => [['id' => 'r1', 'amount' => 10]]];
        $mission['payload']['credit_cap'] = 10; $this->store->save($mission);
        $this->extensions = ['reservation-2'];
        // 9 credits engaged out of 10: the slice grows before the turn is cut.
        $this->turns = [['id' => 't_1', 'status' => 'in_progress', 'usage' => ['input_tokens' => 8, 'output_tokens' => 1]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        $after = $this->store->get($mission['id']);
        self::assertSame('running', $after['status']);
        self::assertEquals(20, $after['payload']['credit_cap']);
        self::assertSame('reservation-2', $after['payload']['reservations'][1]['id']);
        self::assertArrayNotHasKey('stop_reason', $after['payload']);
    }
    public function testAnExhaustedBalanceStopsCleanlyAndWaitsForCredits(): void
    {
        $mission = $this->mission; $mission['payload'] += ['auto_budget' => true, 'budget_slice' => 10, 'reservations' => [['id' => 'r1', 'amount' => 10]]];
        $mission['payload']['credit_cap'] = 10; $this->store->save($mission);
        $this->extensions = [null];
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 9, 'output_tokens' => 1]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        $after = $this->store->get($mission['id']);
        self::assertSame('waiting_budget', $after['status']);
        self::assertSame('budget', $after['payload']['stop_reason']);
        self::assertEquals(10, $after['payload']['credit_cap']);
        self::assertNull($after['payload']['charged_credits'], 'nothing is charged beyond the reserved slice');
    }
    public function testStoppingAnAgentThatReachedItsBudgetEndsIt(): void
    {
        // 26/09 : « Arrêter » sur un travail au budget atteint ne faisait rien, la demande
        // attendait des crédits pour toujours et la commande d'arrêt restait en attente.
        $mission = $this->mission; $mission['payload']['credit_cap'] = 10; $this->store->save($mission);
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 9, 'output_tokens' => 1]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame('waiting_budget', $this->store->get($mission['id'])['status']);

        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'stop', ['type' => 'cancel'], $mission['id']);
        $this->runner->tick($this->run['id']);
        self::assertSame('cancelled', $this->store->get($mission['id'])['status']);
    }
    public function testAMandatedMissionKeepsItsCeiling(): void
    {
        $mission = $this->mission; $mission['payload']['credit_cap'] = 10; $mission['payload']['created_by_trigger'] = 'trigger-1'; $this->store->save($mission);
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 9, 'output_tokens' => 1]]];
        self::assertFalse($this->runner->tick($this->run['id']));
        self::assertSame([], $this->extensionCalls);
        self::assertSame('waiting_budget', $this->store->get($mission['id'])['status']);
    }
    public function testABudgetAddedDuringATickLiftsTheStopDecidedWithTheOldCeiling(): void
    {
        $mission = $this->mission; $mission['payload']['credit_cap'] = 10; $mission['payload']['auto_budget'] = false;
        $mission['payload']['stop_reason'] = 'budget'; $mission['status'] = 'waiting_budget'; $this->store->save($mission);
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 9, 'output_tokens' => 1]]];
        // La personne ajoute 20 crédits juste après que ce passage, sur l'ancien plafond, a décidé l'arrêt.
        $this->onCancel = function () use ($mission) {
            $raised = $this->store->get($mission['id']);
            $raised['payload']['credit_cap'] = 30; unset($raised['payload']['stop_reason']); $raised['status'] = 'queued';
            $this->store->save($raised, 'mission.budget');
        };
        $this->runner->tick($this->run['id']);
        $after = $this->store->get($mission['id']);
        self::assertArrayNotHasKey('stop_reason', $after['payload']);
        self::assertNotSame('waiting_budget', $after['status']);
    }
    public function testUnknownNativeCostsAreMeasuredLocallyAndNeverBlockSettlement(): void
    {
        $mission = $this->mission;
        $mission['payload']['configuration']['profile'] = ['credits' => ['input' => 1, 'cached_input' => 0, 'output' => 1, 'sandbox' => 2, 'web_search' => 3],
            'environment' => ['type' => 'openai_hosted'], 'native_tools' => [['type' => 'web_search']]];
        $this->store->save($mission);
        $this->items = [['id' => 'ws_1', 'type' => 'web_search_call', 'status' => 'completed'], ['id' => 'ws_2', 'type' => 'web_search_call', 'status' => 'completed'],
            ['id' => 'fn_1', 'type' => 'function_call', 'status' => 'completed']];
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        self::assertTrue($this->runner->tick($this->run['id']));
        $after = $this->store->get($mission['id']);
        self::assertSame('succeeded', $after['status']);
        self::assertSame('settled', $after['payload']['financial_status']);
        // 3 tokens + 2 searches x 3 + 5 container minutes (minimum) x 2.
        self::assertSame(19.0, (float) $after['payload']['charged_credits']);
        self::assertSame(['web_search_calls' => 2, 'sandbox_minutes' => 5], $after['payload']['native_measure']);
    }
    public function testAManualCostCorrectionWinsOverTheLocalMeasure(): void
    {
        $mission = $this->mission;
        $mission['payload']['configuration']['profile'] = ['credits' => ['input' => 1, 'cached_input' => 0, 'output' => 1, 'sandbox' => 2, 'web_search' => 3], 'environment' => ['type' => 'openai_hosted']];
        $mission['payload']['native_credits'] = 4; $this->store->save($mission);
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        self::assertTrue($this->runner->tick($this->run['id']));
        self::assertSame(7.0, (float) $this->store->get($mission['id'])['payload']['charged_credits']);
    }

    public function testAPendingQuestionShowsAsWaitingForThePersonNotForAnApproval(): void
    {
        $this->store->create('operation', $this->mission['workspace_id'], $this->mission['owner_id'], 'question',
            ['name' => 'ask_user', 'arguments' => ['question' => 'Quel format ?', 'options' => ['Note', 'Rapport']], 'result' => null],
            $this->mission['id'], 'waiting_answer');
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];

        self::assertFalse($this->runner->tick($this->run['id']));

        $mission = $this->store->get($this->mission['id']);
        self::assertSame('waiting_user', $mission['status']);
        self::assertNull($mission['payload']['charged_credits'], 'une question ne solde pas la demande');
    }

    public function testAccessibleSubagentResultIsSavedAndAttachedToHistory(): void
    {
        $this->turns = [['id' => 't_main', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $this->subagents = [['id' => 'sub_1', 'name' => 'Recherche', 'status' => 'completed']];
        $this->subagentTurns = [['id' => 't_sub', 'status' => 'completed', 'model' => 'test', 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]];
        $this->items = [['id' => 'item_sub', 'turn_id' => 't_sub', 'role' => 'assistant', 'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => 'Résultat vérifiable du sous-agent']]]];
        $mission = $this->mission;
        $mission['payload']['configuration']['profile']['multi_agent'] = ['enabled' => true];
        $this->store->save($mission);

        self::assertTrue($this->runner->tick($this->run['id']));
        $item = $this->store->list('item', $mission['workspace_id'], $mission['id'])[0];
        self::assertSame('sub_1', $item['payload']['item']['subagent_id']);
        $subagent = $this->store->list('subagent', $mission['workspace_id'], $mission['id'])[0];
        self::assertTrue($subagent['payload']['result_available']);
        self::assertTrue($subagent['payload']['details_from_saved_items']);
        self::assertCount(1, $this->store->list('artifact', $mission['workspace_id'], $mission['id']));
    }

    /**
     * Constaté le 16/09/2026 sur une vraie session : sept messages d'avancement
     * étaient devenus sept documents de bibliothèque. Seule la réponse en reste un.
     */
    public function testProgressMessagesDoNotBecomeLibraryDocuments(): void
    {
        $this->turns = [['id' => 't_1', 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]];
        $this->items = [
            ['id' => 'item_step', 'turn_id' => 't_1', 'role' => 'assistant', 'status' => 'completed', 'phase' => 'commentary',
                'content' => [['type' => 'output_text', 'text' => 'Je vais d’abord lire le document.']]],
            ['id' => 'item_answer', 'turn_id' => 't_1', 'role' => 'assistant', 'status' => 'completed', 'phase' => 'final_answer',
                'content' => [['type' => 'output_text', 'text' => 'Voici le compte rendu.']]],
        ];

        self::assertTrue($this->runner->tick($this->run['id']));

        self::assertCount(1, $this->store->list('artifact', $this->mission['workspace_id'], $this->mission['id']));
    }

    /** Un fichier écrit au terminal est nommé dans la relance ; les entrées lues ne le sont pas. */
    public function testWrittenFilesAreFoundInCommands(): void
    {
        $row = fn (string $command) => ['payload' => ['item' => ['type' => 'command_execution', 'command' => $command]]];
        self::assertSame(['/workspace/outputs/faq.md', '/workspace/notes.txt'], \AgentWork\Application\MissionRunner::writtenFiles([
            $row("/bin/bash -c \"cat > /workspace/outputs/faq.md <<'EOF'\""),
            $row("echo x | tee -a '/workspace/notes.txt'"),
            $row("sed -n '1,20p' /workspace/inputs/0-politique.txt > /workspace/inputs/copy.txt"),
            $row('ls /workspace/outputs'),
        ]));
    }
}
