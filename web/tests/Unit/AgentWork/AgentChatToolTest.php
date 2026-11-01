<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use AgentWork\Application\{AgentComposition, AgentDefinitions, AgentSchedules, MissionMandates, MissionTriggers, ConnectionGrants, MissionAccess, MissionBillingInterface, MissionConfigurations, MissionMembership, MissionPreparations, MissionService};
use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Chat\{AgentToolProvider, AutomationThread, CallAgentTool};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Entities\{AbstractLibraryItemEntity, ConversationEntity, MessageEntity};
use Ai\Domain\ValueObjects\{Content, Model};
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName, Role};
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * L'Agent comme capacité du chat : le LLM appelle call_agent, le mode choisi
 * décide si le travail attend l'accord ou part, et le chat le retrouve.
 */
final class AgentChatToolTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $owner;
    private WorkspaceEntity $workspace;
    private ConversationEntity $conversation;
    private ?AbstractLibraryItemEntity $page = null;
    private ?UserEntity $member = null;
    private string $agentId;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);

        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $this->owner->setRole(Role::ADMIN);
        // The scenarios are a French-speaking agency's: its routines ask their Agent in French (r07).
        $this->owner->setLanguage(new \User\Domain\ValueObjects\Language('fr-FR'));
        $this->workspace = $this->owner->getCurrentWorkspace();
        $this->workspace->setCreditCount(new CreditCount(1000));
        $this->conversation = new ConversationEntity($this->workspace, $this->owner);

        $this->store->create('runtime_profile', 'platform', (string) $this->owner->getId(), 'agent-v1', ['model' => 'agent-v1', 'profile' => $this->profile()], status: 'published');
        $this->agentId = $this->definitions()->save($this->owner, [
            'name' => 'Rapports', 'description' => 'Rédige des rapports.', 'provider' => Provider::OPENAI, 'model' => 'agent-v1',
            'instructions' => 'Rédige.', 'resources' => [], 'status' => true,
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]),
            'modes' => [AuthorizationMode::MANUAL, AuthorizationMode::AUTO], 'asks_budget' => true,
        ], 'agent')['id'];
    }

    public function testTheChatOffersTheAgentAndItsWorkReturnsToTheConversation(): void
    {
        $provider = $this->provider();
        $message = $this->message('Fais un rapport sur l’actualité de l’IA.', ['authorization_mode' => AuthorizationMode::MANUAL]);

        $tools = iterator_to_array($provider->getToolsForMessage($message));
        self::assertInstanceOf(CallAgentTool::class, $tools[CallAgentTool::KEY]);
        self::assertStringContainsString('Rapports : Rédige des rapports.', (string) $provider->instructionsFor($message));

        // « Demander mon accord » : une proposition, rien ne part.
        $waiting = $provider->run($message, ['agent_id' => $this->agentId, 'task' => 'Rapport sur l’actualité de l’IA.']);
        self::assertSame('awaiting_confirmation', $waiting['status']);
        self::assertNull($this->store->byKey('mission', (string) $this->workspace->getId(), $this->owner->getId() . ':proposal:' . $waiting['preparation_id']));
        self::assertSame($waiting, $provider->run($message, ['agent_id' => $this->agentId, 'task' => 'Rapport sur l’actualité de l’IA.']), 'Une reprise du tour ne duplique rien.');

        // « Annuler » vaut pour tous les appareils : la proposition ne se lance plus.
        $preparations = new MissionPreparations($this->store, $this->access(), $this->definitions());
        self::assertSame('cancelled', $preparations->cancel($waiting['preparation_id'], $this->workspace, $this->owner)['status']);
        try { $preparations->launch($waiting['preparation_id'], $this->workspace, $this->owner, ['accepted' => true], 'k', $this->missions()); self::fail(); }
        catch (MissionException $error) { self::assertSame('preparation_cancelled', $error->reason); }

        // « Décider pour moi » : le travail part aussitôt, depuis le chat.
        $auto = $this->message('Et envoie-le à Marc.', ['authorization_mode' => AuthorizationMode::AUTO]);
        $started = $provider->run($auto, ['agent_id' => $this->agentId, 'task' => 'Envoie le rapport à Marc.']);
        self::assertSame("started", $started["status"], json_encode($started));
        $mission = $this->store->get($started['mission_id'], (string) $this->workspace->getId());
        self::assertSame('chat', $mission['payload']['created_by_trigger']);
        self::assertSame((string) $this->conversation->getId(), $mission['payload']['conversation_id']);
        self::assertSame($started['preparation_id'], $mission['payload']['preparation_id']);

        // Un mode que l'Agent n'autorise pas est refusé.
        $bypass = $this->message('Vas-y sans me demander.', ['authorization_mode' => AuthorizationMode::BYPASS]);
        self::assertSame(['status' => 'unavailable', 'reason' => 'authorization_mode_not_allowed'],
            $provider->run($bypass, ['agent_id' => $this->agentId, 'task' => 'Envoie tout.']));

        // Au tour suivant, le chat sait ce que l'Agent a en cours.
        $work = (string) $this->provider()->instructionsFor($this->message('Où en est-il ?'));
        self::assertStringContainsString('Proposed, not started', $work);
        self::assertStringContainsString('Request: Envoie le rapport à Marc.', $work);

        // Le travail suivant reçoit le livrable du précédent (22/09 : un automatisme partait sans lui).
        $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], 'deposited-note',
            ['path' => 'note.md', 'document_id' => (string) $this->conversation->getId()], $mission['id'], 'done');
        // Supprimé depuis : ignoré, sans faire échouer la demande.
        $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], 'deleted-note',
            ['path' => 'old.md', 'document_id' => 'doc-gone'], $mission['id'], 'done');
        $next = $this->provider()->run($this->message('Mets-la à jour.', ['authorization_mode' => AuthorizationMode::AUTO]),
            ['agent_id' => $this->agentId, 'task' => 'Mets la note à jour.']);
        self::assertSame('started', $next['status'], json_encode($next));
        $sources = $this->store->get($next['mission_id'], (string) $this->workspace->getId())['payload']['sources'];
        self::assertContains(['type' => 'library_item', 'id' => (string) $this->conversation->getId()], $sources);
        self::assertNotContains(['type' => 'library_item', 'id' => 'doc-gone'], $sources);

        // Supprimer la conversation arrête le travail lancé.
        $this->provider()->release($this->conversation);
        $command = iterator_to_array($this->store->all('command', (string) $this->workspace->getId(), $mission['id']));
        self::assertContains('cancel', array_map(fn ($row) => $row['payload']['type'], $command));
    }

    public function testWorkLaunchedFromTheChatNeverSpendsMoreThanItsSignedBudget(): void
    {
        $provider = $this->provider();

        // Sans carte ni montant (décision d'Yves, 26/09) : personne n'a rien signé, le budget
        // suit le travail et ne s'étend que dans le solde de l'espace.
        $auto = $provider->run($this->message('Fais le rapport.', ['authorization_mode' => AuthorizationMode::AUTO]),
            ['agent_id' => $this->agentId, 'task' => 'Rapport.']);
        self::assertSame('started', $auto['status'], json_encode($auto));
        self::assertSame(1000.0, $auto['available_credits']);
        $mission = $this->store->get($auto['mission_id'], (string) $this->workspace->getId());
        self::assertTrue($mission['payload']['auto_budget']);
        self::assertLessThanOrEqual(1000.0, $mission['payload']['credit_cap']);
        self::assertTrue(MissionService::publicView($mission)['auto_budget']);
        // Un ajout au budget, lui aussi, reste dans ce que l'espace peut engager.
        try { $this->missions()->command($mission, $this->workspace, $this->owner, 'budget', ['additional_credits' => 5000, 'accept_credit_cap' => true], 'more'); self::fail(); }
        catch (MissionException $error) { self::assertSame('credit_cap_exceeds_balance', $error->reason); }

        // Le montant donné par la personne est le plafond.
        $given = $provider->run($this->message('Rapport, 250 crédits maximum.', ['authorization_mode' => AuthorizationMode::AUTO]),
            ['agent_id' => $this->agentId, 'task' => 'Rapport.', 'budget_credits' => 250]);
        self::assertEquals(250, $this->store->get($given['mission_id'], (string) $this->workspace->getId())['payload']['credit_cap']);

        // Jamais au-delà de ce que l'espace peut engager.
        self::assertSame(['status' => 'unavailable', 'reason' => 'credit_cap_exceeds_balance'],
            $provider->run($this->message('Rapport à 5000 crédits.', ['authorization_mode' => AuthorizationMode::AUTO]),
                ['agent_id' => $this->agentId, 'task' => 'Gros rapport.', 'budget_credits' => 5000]));

        // Tout plafond signé se mesure au solde du jour, celui d'un automatisme signé la semaine passée aussi.
        try { $this->missions()->create($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'prompt' => 'Rapport.', 'credit_cap' => 5000, 'accept_credit_cap' => true], 'run', 'chat'); self::fail(); }
        catch (MissionException $error) { self::assertSame('credit_cap_exceeds_balance', $error->reason); }

        // Sur la carte, la personne fixe le montant au moment de lancer.
        $waiting = $provider->run($this->message('Rapport annuel.', ['authorization_mode' => AuthorizationMode::MANUAL]),
            ['agent_id' => $this->agentId, 'task' => 'Rapport annuel.']);
        $preparations = new MissionPreparations($this->store, $this->access(), $this->definitions());
        try { $preparations->launch($waiting['preparation_id'], $this->workspace, $this->owner, ['accepted' => true, 'credit_cap' => 0], 'bad', $this->missions()); self::fail(); }
        catch (MissionException $error) { self::assertSame('invalid_credit_cap', $error->reason); }
        $launched = $preparations->launch($waiting['preparation_id'], $this->workspace, $this->owner, ['accepted' => true, 'credit_cap' => 120], 'ok', $this->missions());
        self::assertEquals([120, false], [$launched['payload']['credit_cap'], $launched['payload']['auto_budget']]);
    }

    public function testAnAgentAskedFromAPagesChatMayPutItsWorkInThatPageAsItself(): void
    {
        // e24: « place the film at the end of the page » — the Agent said it had, with no way to.
        $this->page = \Tests\Support\Fixtures::document($this->workspace, $this->owner, 'Storyboard');
        $this->conversation->addMeta('editor_document_id', (string) $this->page->getId());

        $started = $this->provider()->run($this->message('Monte le film.', ['authorization_mode' => AuthorizationMode::AUTO]),
            ['agent_id' => $this->agentId, 'task' => 'Monte le film et pose-le à la fin de la page.']);
        $mission = $this->store->get($started['mission_id'], (string) $this->workspace->getId());

        self::assertSame((string) $this->page->getId(), \AgentWork\Application\MissionTools::pageOf($mission));
        self::assertNull(\AgentWork\Application\MissionTools::routineOf($mission), 'its writing is the Agent’s, not a Routine’s');
    }

    public function testAPrecisionBasedOnAStaleRunningSnapshotCannotReachCompletedWork(): void
    {
        $started = $this->provider()->run($this->message('Rédige une note.', ['authorization_mode' => AuthorizationMode::AUTO]),
            ['agent_id' => $this->agentId, 'task' => 'Rédige une note.']);
        $stale = $this->store->get($started['mission_id'], (string) $this->workspace->getId());
        $completed = $stale;
        $completed['status'] = 'succeeded';
        $this->store->save($completed);

        try {
            $this->missions()->command($stale, $this->workspace, $this->owner, 'message', ['text' => 'Ajoute une conclusion.'], 'late-precision');
            self::fail('A completed mission accepted a late precision.');
        } catch (MissionException $error) {
            self::assertSame('create_new_mission_for_completed_work', $error->reason);
        }
        self::assertNull($this->store->byKey('command', $stale['workspace_id'], $stale['id'] . ':late-precision'));
    }

    public function testAnAcceptedPrecisionCanBeReplayedAfterTheMissionFinishes(): void
    {
        $started = $this->provider()->run($this->message('Rédige une note.', ['authorization_mode' => AuthorizationMode::AUTO]),
            ['agent_id' => $this->agentId, 'task' => 'Rédige une note.']);
        $before = $this->store->get($started['mission_id'], (string) $this->workspace->getId());
        $missions = $this->missions();
        $missions->command($before, $this->workspace, $this->owner, 'message', ['text' => 'Ajoute une conclusion.'], 'same-gesture');
        $completed = $this->store->get($before['id'], $before['workspace_id']);
        $completed['status'] = 'succeeded';
        $this->store->save($completed);

        $replayed = $missions->command($before, $this->workspace, $this->owner, 'message', ['text' => 'Ajoute une conclusion.'], 'same-gesture');
        self::assertSame('succeeded', $replayed['status']);
        self::assertNotNull($this->store->byKey('command', $before['workspace_id'], $before['id'] . ':same-gesture'));
    }

    public function testTheAdminCanSpareAnAgentTheBudgetCard(): void
    {
        // 25/09 : même une demande simple passait par la carte budget + « Lancer ».
        $definition = $this->definitions()->read($this->owner, $this->agentId);
        unset($definition['asks_budget']);
        self::assertFalse($this->definitions()->save($this->owner, $definition, 'agent', $this->agentId)['asks_budget'], 'Fermée par défaut.');

        $started = $this->provider()->run($this->message('Résume ce fil.', ['authorization_mode' => AuthorizationMode::MANUAL]),
            ['agent_id' => $this->agentId, 'task' => 'Résumé.']);
        self::assertSame('started', $started['status'], json_encode($started));
        $mission = $this->store->get($started['mission_id'], (string) $this->workspace->getId());
        // Toujours « Demander mon accord » pendant le travail ; personne n'a signé de montant,
        // le budget suit donc le travail dans le solde de l'espace.
        self::assertSame(AuthorizationMode::MANUAL, $mission['payload']['authorization_mode']);
        self::assertTrue($mission['payload']['auto_budget']);

        // Un montant donné par la personne reste un plafond signé.
        $capped = $this->provider()->run($this->message('Résume ce fil.', ['authorization_mode' => AuthorizationMode::MANUAL]),
            ['agent_id' => $this->agentId, 'task' => 'Résumé, 30 crédits maximum.', 'budget_credits' => 30]);
        $mission = $this->store->get($capped['mission_id'], (string) $this->workspace->getId());
        self::assertFalse($mission['payload']['auto_budget']);
        self::assertEquals(30.0, $mission['payload']['credit_cap']);
    }

    public function testTheStudioSettingsChosenInTheChatTravelWithTheWork(): void
    {
        // 23/09 : le mode Studio du chat n'était qu'une consigne en texte ; il suit le travail
        // pour que ses générations s'y tiennent (MissionMedia::briefed).
        $message = $this->message('Fais la pub.', ['authorization_mode' => AuthorizationMode::MANUAL]);
        $message->addMeta('studio_brief', ['kind' => 'video', 'model' => 'kling', 'params' => ['duration' => '10'], 'negative_prompt' => 'texte']);
        $waiting = $this->provider()->run($message, ['agent_id' => $this->agentId, 'task' => 'Pub de 10 s.']);
        $mission = (new MissionPreparations($this->store, $this->access(), $this->definitions()))
            ->launch($waiting['preparation_id'], $this->workspace, $this->owner, ['accepted' => true], 'ok', $this->missions());

        self::assertSame(['kind' => 'video', 'model' => 'kling', 'params' => ['duration' => '10'], 'negative_prompt' => 'texte'], $mission['payload']['studio_brief']);
        self::assertStringContainsString('model « kling »', $mission['payload']['prompt']);
    }

    public function testNoAgentMeansNoTool(): void
    {
        $this->definitions()->save($this->owner, ['status' => false, 'revision' => $this->store->get($this->agentId, 'platform')['revision']]
            + $this->store->get($this->agentId, 'platform')['payload'], 'off', $this->agentId);

        self::assertSame([], iterator_to_array($this->provider()->getToolsForMessage($this->message('Bonjour'))));
    }

    public function testMemoryWorkOnlyGoesToAClaudeAgentThatAllowsIt(): void
    {
        $missions = $this->missions();
        try {
            $missions->create($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'prompt' => 'Consolide.', 'dream' => ['memory_id' => 'x', 'mission_ids' => ['y']]], 'dream');
            self::fail('Un Agent sans Dreams ne consolide pas une mémoire.');
        } catch (MissionException $error) { self::assertSame('dream_agent_required', $error->reason); }
        try {
            $source = $missions->create($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'prompt' => 'Rapport.'], 'source');
            $missions->continueWithClaude($source, $this->workspace, $this->owner, ['agent_id' => $this->agentId, 'prompt' => 'Poursuis.'], 'transfer');
            self::fail('Continuer avec Claude demande un Agent Claude.');
        } catch (MissionException $error) { self::assertSame('claude_agent_required', $error->reason); }
    }

    public function testAnAutomationAskedInTheChatRunsOnlyAfterThePersonTurnsItOnAndReportsBackHere(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $ask = ['agent_id' => $this->agentId, 'task' => 'Rapport IA.', 'label' => 'Rapport du lundi', 'every' => 'week',
            'first_run' => '2030-01-07T09:00', 'conversation_id' => (string) $this->conversation->getId()];

        // Personne ne regardera : un Agent qui n'autorise pas l'accès complet ne peut pas être programmé.
        try { $schedules->propose($this->workspace, $this->owner, $ask, 'ask'); self::fail('Un Agent attentif ne tourne pas seul.'); }
        catch (MissionException $error) { self::assertSame('agent_unattended_not_allowed', $error->reason); }

        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);

        // Le chat propose ; rien ne tourne encore. Sans montant, l'estimation d'une exécution est proposée.
        $proposal = $schedules->propose($this->workspace, $this->owner, $ask, 'ask-2');
        self::assertSame('active', $proposal['status']);
        self::assertGreaterThan(0, $proposal['credit_cap']);
        self::assertSame([], $this->store->list('trigger', (string) $this->workspace->getId()));
        try { $schedules->accept($proposal['id'], $this->workspace, $this->owner, 'Europe/Paris', 0); self::fail(); }
        catch (MissionException $error) { self::assertSame('invalid_credit_cap', $error->reason); }

        // La personne active avec 40 crédits par exécution : l'accord devient un mandat daté,
        // et l'automatisme part à l'heure dite.
        $accepted = $schedules->accept($proposal['id'], $this->workspace, $this->owner, 'Europe/Paris', 40);
        self::assertEquals(40, $accepted['credit_cap']);
        self::assertSame('accepted', $accepted['status']);
        self::assertSame((new \DateTimeImmutable('2030-01-07 09:00', new \DateTimeZone('Europe/Paris')))->getTimestamp(), $accepted['automation']['next_at']);
        self::assertSame($accepted, $schedules->accept($proposal['id'], $this->workspace, $this->owner, 'Europe/Paris'), 'Un second clic ne crée rien.');

        $trigger = $this->store->get($accepted['automation']['id']);
        $trigger['next_at'] = time() - 1; $this->store->save($trigger);
        $triggers->dispatch();

        $mission = $this->store->list('mission', (string) $this->workspace->getId())[0];
        self::assertSame($trigger['id'], $mission['payload']['created_by_trigger']);
        self::assertSame($this->agentId, $mission['payload']['configuration']['agent_definition_id']);
        // Chaque exécution ouvre sa propre conversation, comme une session de Claude,
        // et non celle où la routine a été demandée.
        self::assertNotEmpty($mission['payload']['conversation_id']);
        self::assertNotSame((string) $this->conversation->getId(), $mission['payload']['conversation_id']);
        self::assertSame($mission['payload']['conversation_id'], $this->store->list('routine_conversation', (string) $this->workspace->getId())[0]['payload']['conversation_id']);
        // La fin d'une exécution se dit par l'avis de la routine, pas par l'e-mail générique.
        self::assertFalse($mission['payload']['notify_email']);
        // Chaque exécution a son plafond signé, qui ne s'étend pas seul…
        self::assertEquals([40, false], [$mission['payload']['credit_cap'], $mission['payload']['auto_budget']]);
        // …mais que la personne peut compléter pour cette exécution.
        $raised = $missions->command($mission, $this->workspace, $this->owner, 'budget', ['additional_credits' => 10, 'accept_credit_cap' => true], 'more');
        self::assertEquals(50, $raised['payload']['credit_cap']);
        $mission = $this->store->get($mission['id']);
        // Le résultat revient dans la conversation d'origine, avec la carte de l'Agent.
        self::assertSame(['mission:' . $mission['id']], $this->conversation->getMeta('agent_work'));
        $answer = $this->conversation->getLastMessage()->getParts()->toArray()[0];
        self::assertSame([CallAgentTool::KEY, 'started', $mission['id']], [$answer['name'], json_decode($answer['result'], true)['status'], json_decode($answer['result'], true)['mission_id']]);

        // L'exécution suivante part de ce que la précédente a déposé.
        $mission['status'] = 'succeeded'; $this->store->save($mission);
        $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], 'weekly-note',
            ['path' => 'note.md', 'document_id' => (string) $this->conversation->getId()], $mission['id'], 'done');
        $trigger = $this->store->get($trigger['id']); $trigger['next_at'] = time() - 2; $this->store->save($trigger);
        $triggers->dispatch();
        $next = $this->store->list('mission', (string) $this->workspace->getId())[0];
        self::assertNotSame($mission['id'], $next['id']);
        self::assertSame(['type' => 'library_item', 'id' => (string) $this->conversation->getId()], $next['payload']['sources'][0]);
        self::assertStringContainsString('version la plus récente', $next['payload']['prompt']);

        // Un automatisme d'avant les Agents s'arrête et dit pourquoi.
        $legacy = ['model' => 'agent-v1', 'prompt' => 'x'];
        $consent = (new MissionMandates($this->store))->create((string) $this->workspace->getId(), (string) $this->owner->getId(),
            ['accepted' => true, 'expires_at' => time() + 600, 'mission' => $legacy], 'old-consent');
        $old = $this->store->create('trigger', (string) $this->workspace->getId(), (string) $this->owner->getId(), 'old',
            ['type' => 'schedule', 'interval_seconds' => 86400, 'timezone' => 'UTC', 'mandate_id' => $consent['id'], 'mission' => $legacy], null, 'active');
        $old['next_at'] = time() - 1; $this->store->save($old);
        $triggers->dispatch();
        self::assertSame(['blocked', 'automation_agent_required'], [$this->store->get($old['id'])['status'], $this->store->get($old['id'])['payload']['error']]);
    }

    public function testARoutineWrittenOnTheRoutinesPageRunsOnItsRhythmAndCanBeChanged(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $form = ['name' => 'Briefing du matin', 'task' => 'Résume les nouvelles du secteur.', 'agent_id' => $this->agentId,
            'schedule' => ['every' => 'weekdays', 'time' => '09:00'], 'notify' => false];

        try { $schedules->createRoutine($this->workspace, $this->owner, ['name' => ''] + $form, 'Europe/Paris', 'no-name'); self::fail(); }
        catch (MissionException $error) { self::assertSame('routine_name_required', $error->reason); }

        // Enregistrer le formulaire vaut accord : la routine est active, sur les jours ouvrés à 9 h,
        // avec trois fois l'estimation d'une exécution quand aucun budget n'est donné.
        $routine = $schedules->createRoutine($this->workspace, $this->owner, $form, 'Europe/Paris', 'form');
        $zone = new \DateTimeZone('Europe/Paris');
        $at = (new \DateTimeImmutable('@' . $routine['next_at']))->setTimezone($zone);
        self::assertSame(['active', 'Briefing du matin', [1, 2, 3, 4, 5]], [$routine['status'], $routine['payload']['label'], $routine['payload']['days']]);
        self::assertSame('09:00', $at->format('H:i'));
        self::assertLessThanOrEqual(5, (int) $at->format('N'));
        self::assertGreaterThanOrEqual(1, $routine['payload']['mission']['credit_cap']);

        // « Lancer maintenant » ajoute une exécution sans toucher au rythme, et respecte « pas d'e-mail ».
        $run = $triggers->runNow($routine, $this->workspace, $this->owner, 'now-1');
        self::assertSame([$routine['id'], false], [$run['payload']['created_by_trigger'], $run['payload']['notify_email']]);
        self::assertSame($routine['next_at'], $this->store->get($routine['id'])['next_at']);

        // Modifier, c'est un nouvel accord : l'ancien est retiré. Ici, une seule fois, avec 30 crédits.
        $date = (new \DateTimeImmutable('+2 days', $zone))->format('Y-m-d');
        $changed = $schedules->updateRoutine($routine['id'], $this->workspace, $this->owner,
            ['schedule' => ['every' => 'once', 'date' => $date, 'time' => '10:30'], 'credit_cap' => 30] + $form, 'Europe/Paris', 'edit');
        self::assertNotSame($routine['payload']['mandate_id'], $changed['payload']['mandate_id']);
        self::assertSame('revoked', $this->store->get($routine['payload']['mandate_id'])['status']);
        self::assertEquals([true, 30], [$changed['payload']['once'], $changed['payload']['mission']['credit_cap']]);
        self::assertSame($date . ' 10:30', (new \DateTimeImmutable('@' . $changed['next_at']))->setTimezone($zone)->format('Y-m-d H:i'));

        // Une seule fois : après son exécution, la routine est terminée et ne repart plus.
        $changed['next_at'] = time() - 1; $this->store->save($changed);
        $triggers->dispatch();
        $done = $this->store->get($routine['id']);
        self::assertSame(['completed', PHP_INT_MAX], [$done['status'], $done['next_at']]);

        // A page's Routine (e18), as the chat's accept leaves it: the form doesn't show the page, it keeps it.
        $page = '01a0f77f-2691-70ea-b7bc-ad4e61ef4b9a';
        $done['payload']['mission'] += ['document_id' => $page, 'routine_label' => 'Briefing du matin'];
        $this->store->save($done);
        $kept = $schedules->updateRoutine($routine['id'], $this->workspace, $this->owner, ['name' => 'Point du matin'] + $form, 'Europe/Paris', 'page');
        self::assertSame([$page, 'Point du matin'], [$kept['payload']['mission']['document_id'], $kept['payload']['mission']['routine_label']]);
    }

    public function testAChatProposalCustomizedOnTheRoutinesPageKeepsWhatTheFormDoesNotShow(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $until = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');
        $proposal = $schedules->propose($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'task' => 'Rapport IA.', 'label' => 'Rapport',
            'every' => 'week', 'first_run' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d\T09:00'), 'until' => $until,
            'conversation_id' => (string) $this->conversation->getId()], 'ask');

        // « Personnaliser dans Routines » (r04): saved from the form, it keeps the conversation and the end date.
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['name' => 'Rapport du lundi', 'task' => 'Rapport IA.', 'agent_id' => $this->agentId,
            'schedule' => ['every' => 'week', 'weekday' => 1, 'time' => '09:00'], 'proposal_id' => $proposal['id']], 'Europe/Paris', 'custom');
        self::assertSame((string) $this->conversation->getId(), $routine['payload']['mission']['conversation_id']);
        $mandate = $this->store->get($routine['payload']['mandate_id']);
        self::assertSame((new \DateTimeImmutable($until . ' 23:59:59', new \DateTimeZone('Europe/Paris')))->getTimestamp(), $mandate['payload']['expires_at']);
        self::assertSame('accepted', $schedules->read($proposal['id'], $this->workspace, $this->owner)['status']);
    }

    public function testARoutineRunBudgetsFromTheLastRealCostEndsAtItsCeilingAndCanBeProlonged(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['name' => 'Veille café', 'task' => 'Trois lignes sur le café.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00'], 'credit_cap' => 100], 'Europe/Paris', 'coffee');

        // Une première exécution coûte 20 : la suivante part avec 1,5 fois ce coût réel, sous les 100 signés.
        $first = $triggers->runNow($routine, $this->workspace, $this->owner, 'first');
        $first = $this->store->get($first['id']); $first['status'] = 'succeeded'; $first['payload']['charged_credits'] = 20; $first['payload']['conversation_cost_projected'] = 20; $this->store->save($first);
        $second = $triggers->runNow($routine, $this->workspace, $this->owner, 'second');
        self::assertEquals(30, $second['payload']['credit_cap']);

        // Sans témoin, une exécution arrivée à son plafond s'arrête au lieu d'attendre…
        $second = $this->store->get($second['id']); $second['status'] = 'waiting_budget'; $this->store->save($second);
        $triggers->dispatch();
        $second = $this->store->get($second['id']);
        self::assertTrue($second['payload']['budget_ended']);
        self::assertTrue($second['payload']['cancel_requested']);
        // …et la suivante retrouve le budget signé, pour ne pas s'enfermer dans un montant trop bas.
        $third = $triggers->runNow($routine, $this->workspace, $this->owner, 'third');
        self::assertEquals(100, $third['payload']['credit_cap']);

        // L'historique dit ce qui s'est vraiment passé, avec la conversation de chaque exécution.
        $runs = $triggers->runs($this->store->get($routine['id']));
        self::assertSame(['running', 'budget', 'answered'], array_column($runs, 'outcome'));
        self::assertCount(3, array_unique(array_column($runs, 'conversation_id')));

        // Le plus haut des cinq dernières, pas la dernière seule : une exécution à 12
        // après une à 20 laisse 30, pas 18 (24/09 : un briefing à 88 puis 135).
        $third = $this->store->get($third['id']); $third['status'] = 'succeeded'; $third['payload']['charged_credits'] = 12; $third['payload']['conversation_cost_projected'] = 12; $this->store->save($third);
        self::assertEquals(30, $triggers->runNow($routine, $this->workspace, $this->owner, 'fourth')['payload']['credit_cap']);

        // Une autorisation échue se prolonge d'un an ; la routine repart au prochain rendez-vous.
        $blocked = $this->store->get($routine['id']); $blocked['status'] = 'blocked'; $blocked['payload']['error'] = 'mandate_requires_renewal'; $blocked['next_at'] = time() - 3 * 86400; $this->store->save($blocked);
        $renewed = $schedules->renewRoutine($routine['id'], $this->workspace, $this->owner, 'renew');
        self::assertSame('active', $renewed['status']);
        self::assertArrayNotHasKey('error', $renewed['payload']);
        self::assertGreaterThan(time(), $renewed['next_at']);
        self::assertNotSame($routine['payload']['mandate_id'], $renewed['payload']['mandate_id']);
    }

    public function testARoutineOnlyGetsTheConnectorsTheAdminAllowsItsAgent(): void
    {
        $missions = $this->missions();
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), new MissionTriggers($this->store, $missions, $this->access(), $this->thread()));
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'connectors' => ['Gmail'], 'revision' => $row['revision']] + $row['payload'], 'connectors', $this->agentId);
        $form = ['name' => 'Tri du courrier', 'task' => 'Trie mes e-mails.', 'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '08:00'], 'credit_cap' => 20];

        try { $schedules->createRoutine($this->workspace, $this->owner, ['connectors' => ['slack']] + $form, 'Europe/Paris', 'slack'); self::fail('Slack n’est pas permis à cet Agent.'); }
        catch (MissionException $error) { self::assertSame('connector_not_allowed', $error->reason); }

        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['connectors' => ['gmail']] + $form, 'Europe/Paris', 'gmail');
        self::assertSame(['gmail'], $routine['payload']['mission']['connectors']);
    }

    public function testARunEndsWithAOneLineSummaryAndStaysQuietWhenThereIsNothingToReport(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['name' => 'Cours du café', 'task' => 'Surveille le cours du café.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00'], 'credit_cap' => 20, 'notify_only_when' => true], 'Europe/Paris', 'coffee-watch');
        self::assertTrue($routine['payload']['notify_only_when']);

        // L'Agent est prié de finir par une ligne « Résumé : », qui peut dire « rien à signaler ».
        $quiet = $triggers->runNow($routine, $this->workspace, $this->owner, 'quiet');
        self::assertStringContainsString('« Résumé : rien à signaler »', $quiet['payload']['prompt']);
        $news = $triggers->runNow($routine, $this->workspace, $this->owner, 'news');
        foreach ([[$quiet, "Rien de neuf aujourd'hui.
**Résumé :** rien à signaler"], [$news, "Le cours a bondi.
Résumé : le café gagne 4 % à Londres."]] as [$mission, $answer]) {
            $this->store->create('item', $mission['workspace_id'], $mission['owner_id'], 'answer-' . $mission['id'],
                ['item' => ['role' => 'assistant', 'phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => $answer]]]], $mission['id'], 'done');
            $mission = $this->store->get($mission['id']); $mission['status'] = 'succeeded'; $mission['payload']['finished_at'] = time(); $this->store->save($mission);
        }

        $triggers->dispatch();

        // Une seule fois par exécution : rien à signaler se tait, une nouvelle se dit avec son résumé.
        $notices = array_column(array_map(fn ($n) => ['mission' => $n['key'] ?? null] + $n['payload'], $this->store->list('routine_notice', (string) $this->workspace->getId())), null, 'summary');
        self::assertFalse($notices['rien à signaler']['sent']);
        self::assertTrue($notices['le café gagne 4 % à Londres.']['sent']);
        self::assertSame(['le café gagne 4 % à Londres.', 'rien à signaler'], array_column($triggers->runs($this->store->get($routine['id'])), 'summary'));
        $triggers->dispatch();
        self::assertCount(2, $this->store->list('routine_notice', (string) $this->workspace->getId()));
    }

    public function testAnEnglishSpeakingOwnersRoutineAsksAndReadsItsAgentInEnglish(): void
    {
        $this->owner->setLanguage(new \User\Domain\ValueObjects\Language('en-US'));
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['name' => 'Coffee watch', 'task' => 'Watch the coffee price.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00'], 'credit_cap' => 20, 'notify_only_when' => true], 'Europe/Paris', 'en-watch');

        // r07: the hidden requests follow the owner's language, and their answers are read in it.
        $quiet = $triggers->runNow($routine, $this->workspace, $this->owner, 'en-quiet');
        self::assertStringContainsString('“Summary: nothing to report”', $quiet['payload']['prompt']);
        self::assertStringNotContainsString('Résumé', $quiet['payload']['prompt']);
        $failed = $triggers->runNow($routine, $this->workspace, $this->owner, 'en-not-done');
        foreach ([[$quiet, "Nothing new.\n**Summary:** nothing to report"], [$failed, "Summary: Not done — no access to the price feed."]] as [$mission, $answer]) {
            $this->store->create('item', $mission['workspace_id'], $mission['owner_id'], 'answer-' . $mission['id'],
                ['item' => ['role' => 'assistant', 'phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => $answer]]]], $mission['id'], 'done');
            $mission = $this->store->get($mission['id']); $mission['status'] = 'succeeded'; $mission['payload']['finished_at'] = time(); $this->store->save($mission);
        }
        $triggers->dispatch();

        $notices = array_column(array_map(fn ($n) => $n['payload'], $this->store->list('routine_notice', (string) $this->workspace->getId())), null, 'summary');
        self::assertFalse($notices['nothing to report']['sent']);
        self::assertSame('not_done', $notices['Not done — no access to the price feed.']['outcome']);
    }

    public function testAFailedRunIsReportedEvenWithTheNoticeTurnedOff(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['name' => 'Briefing', 'task' => 'Résume mes e-mails.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00'], 'credit_cap' => 20, 'notify' => false], 'Europe/Paris', 'silent');

        // « Un échec est toujours signalé » (r03): the form's promise holds with the notice off; a success stays quiet.
        foreach (['failed' => 'fail', 'succeeded' => 'ok'] as $status => $key) {
            $mission = $this->store->get($triggers->runNow($routine, $this->workspace, $this->owner, $key)['id']);
            $mission['status'] = $status; $mission['payload']['finished_at'] = time(); $this->store->save($mission);
        }
        $triggers->dispatch();

        $sent = array_column(array_map(fn ($n) => $n['payload'], $this->store->list('routine_notice', (string) $this->workspace->getId())), 'sent', 'outcome');
        self::assertTrue($sent['failed']);
        self::assertFalse($sent['answered'] ?? $sent['delivered'] ?? false);
    }

    /**
     * 24/09 : un Agent sans accès à Gmail finissait « Terminé », et un briefing livré
     * puis stoppé au plafond s'affichait « Arrêté au plafond ». L'historique dit ce qui a été fait.
     */
    public function testTheHistorySaysWhenTheWorkWasNotDoneAndWhenADeliveryPrecededTheCeiling(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['name' => 'Briefing', 'task' => 'Résume mes e-mails.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00'], 'credit_cap' => 20, 'notify' => false], 'Europe/Paris', 'briefing');

        // Même sans e-mail de fin, l'Agent est prié de dire s'il n'a pas pu faire le travail.
        $blocked = $triggers->runNow($routine, $this->workspace, $this->owner, 'blocked');
        self::assertStringContainsString('« Résumé : Non fait — »', $blocked['payload']['prompt']);
        $this->store->create('item', $blocked['workspace_id'], $blocked['owner_id'], 'answer-blocked',
            ['item' => ['role' => 'assistant', 'phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => "Je n'ai pas d'outil pour lire Gmail.\nRésumé : Non fait — aucun accès à Gmail."]]]], $blocked['id'], 'done');
        $blocked = $this->store->get($blocked['id']); $blocked['status'] = 'succeeded'; $this->store->save($blocked);

        // Livré, puis arrêté au plafond pendant sa dernière phrase.
        $late = $triggers->runNow($routine, $this->workspace, $this->owner, 'late');
        $this->store->create('artifact', $late['workspace_id'], $late['owner_id'], 'late-note', ['path' => 'note.md'], $late['id'], 'done');
        $late = $this->store->get($late['id']); $late['status'] = 'cancelled'; $late['payload']['budget_ended'] = true; $this->store->save($late);

        self::assertSame(['delivered_budget', 'not_done'], array_column($triggers->runs($this->store->get($routine['id'])), 'outcome'));
    }

    public function testARoutineCanRunOnlyThroughItsApiTokenOrAFolderEvent(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS], 'default_mode' => AuthorizationMode::MANUAL,
            'revision' => $row['revision']] + $row['payload'], 'bypass', $this->agentId);
        $form = ['name' => 'Relance client', 'task' => 'Prépare la relance.', 'agent_id' => $this->agentId, 'schedule' => ['every' => 'none'], 'credit_cap' => 20];

        // Sans planification, il faut un autre déclencheur ; un événement demande un dossier.
        try { $schedules->createRoutine($this->workspace, $this->owner, $form, 'Europe/Paris', 'nothing'); self::fail(); }
        catch (MissionException $error) { self::assertSame('routine_trigger_required', $error->reason); }
        try { $schedules->createRoutine($this->workspace, $this->owner, ['events' => ['folder.document_added']] + $form, 'Europe/Paris', 'no-folder'); self::fail(); }
        catch (MissionException $error) { self::assertSame('event_folder_must_be_selected', $error->reason); }

        // Le jeton n'est montré qu'une fois ; seule son empreinte est gardée.
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['api' => true] + $form, 'Europe/Paris', 'api');
        $token = $routine['api_token'];
        self::assertStringStartsWith('awr_', $token);
        self::assertSame(PHP_INT_MAX, $routine['next_at']);
        self::assertSame(hash('sha256', $token), $this->store->get($routine['id'])['payload']['api']['token_hash']);
        self::assertArrayNotHasKey('api_token', $this->store->get($routine['id']));

        try { $triggers->fire($routine['id'], 'awr_wrong', '', 'call-0'); self::fail(); }
        catch (MissionException $error) { self::assertSame('routine_not_found', $error->reason); }
        $run = $triggers->fire($routine['id'], $token, 'Le client a répondu hier.', 'call-1');
        self::assertSame($routine['id'], $run['payload']['created_by_trigger']);
        self::assertStringContainsString('Précision reçue avec cet appel :' . "\n" . 'Le client a répondu hier.', $run['payload']['prompt']);
        // La conversation montre ce que l'outil externe a envoyé.
        $asked = array_map(fn ($message) => json_encode($message->getParts()->toArray(), JSON_UNESCAPED_UNICODE), iterator_to_array($this->conversation->getMessages(), false));
        self::assertNotEmpty(array_filter($asked, fn ($parts) => str_contains($parts, 'Text received through the API:\\nLe client a répondu hier.')));
        try { $triggers->fire($routine['id'], $token, '', 'call-2'); self::fail('Une exécution par minute au plus.'); }
        catch (MissionException $error) { self::assertSame('routine_rate_limited', $error->reason); }

        // Enregistrer sans régénérer garde le même jeton.
        $kept = $schedules->updateRoutine($routine['id'], $this->workspace, $this->owner, ['api' => true] + $form, 'Europe/Paris', 'edit');
        self::assertArrayNotHasKey('api_token', $kept);
        self::assertSame(hash('sha256', $token), $kept['payload']['api']['token_hash']);

        // Une routine écoute l'événement de son dossier, comme l'ancien déclencheur « event ».
        $listening = ['payload' => ['type' => 'schedule', 'events' => ['folder.document_added'], 'mission' => ['sources' => [['type' => 'work_folder', 'id' => 'folder-1']]]]];
        self::assertTrue(MissionTriggers::listensTo($listening, 'folder.document_added'));
        self::assertFalse(MissionTriggers::listensTo($listening, 'sharepoint.document_ready'));
        self::assertSame('folder-1', MissionTriggers::folderOf($listening));
    }

    /** 27/10: an event about something its owner cannot read is skipped, the routine goes on. */
    public function testAnEventTheOwnerCannotReadIsSkippedNotBlocking(): void
    {
        $triggers = new MissionTriggers($this->store, $this->missions(), $this->access(), $this->thread());
        $unreadable = new \ReflectionMethod($triggers, 'unreadable');
        $ws = (string) $this->workspace->getId(); $owner = (string) $this->owner->getId();
        $event = static fn (string $id): array => ['payload' => ['source' => ['type' => 'library_item', 'id' => $id]]];
        $readable = $this->store->create('event_delivery', $ws, $owner, 'd-readable', ['event_id' => 'e1']);
        $hidden = $this->store->create('event_delivery', $ws, $owner, 'd-hidden', ['event_id' => 'e2']);

        self::assertFalse($unreadable->invoke($triggers, $readable, $event((string) $this->conversation->getId()), $this->workspace, $this->owner));
        self::assertTrue($unreadable->invoke($triggers, $hidden, $event('01a00000-0000-7000-8000-000000000000'), $this->workspace, $this->owner));
        self::assertSame(['skipped', 'source_not_readable'], [$this->store->get($hidden['id'])['status'], $this->store->get($hidden['id'])['payload']['error']]);
    }

    public function testTheAdminDecidesWhetherAnAgentRunsAloneHowOftenAndUpToWhatAmount(): void
    {
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $save = function (array $automation, string $key) {
            $row = $this->store->get($this->agentId, 'platform');
            $this->definitions()->save($this->owner, ['automation' => $automation, 'revision' => $row['revision']] + $row['payload'], $key, $this->agentId);
        };
        $form = ['name' => 'Veille prix', 'task' => 'Relève les prix.', 'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00']];

        // « Automatisable » est un réglage à part : ici sans « Accès complet » dans le chat.
        $save(['enabled' => false], 'closed');
        try { $schedules->createRoutine($this->workspace, $this->owner, $form, 'Europe/Paris', 'closed'); self::fail(); }
        catch (MissionException $error) { self::assertSame('agent_unattended_not_allowed', $error->reason); }

        $save(['enabled' => true, 'max_credits' => 30, 'hourly' => false], 'open');
        self::assertSame(['enabled' => true, 'max_credits' => 30.0, 'hourly' => false], $this->definitions()->availableFor($this->workspace)[0]['automation']);
        try { $schedules->createRoutine($this->workspace, $this->owner, ['schedule' => ['every' => 'hour', 'time' => '09:15']] + $form, 'Europe/Paris', 'hourly'); self::fail(); }
        catch (MissionException $error) { self::assertSame('hourly_not_allowed', $error->reason); }
        try { $schedules->createRoutine($this->workspace, $this->owner, ['credit_cap' => 50] + $form, 'Europe/Paris', 'too-much'); self::fail(); }
        catch (MissionException $error) { self::assertSame('credit_cap_above_agent_max', $error->reason); }
        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['credit_cap' => 25] + $form, 'Europe/Paris', 'fine');
        self::assertEquals(25, $routine['payload']['mission']['credit_cap']);

        // L'admin baisse le maximum ensuite : la prochaine exécution s'y tient.
        $save(['enabled' => true, 'max_credits' => 10, 'hourly' => true], 'lower');
        self::assertEquals(10, $triggers->runNow($routine, $this->workspace, $this->owner, 'after-lower')['payload']['credit_cap']);
        $hourly = $schedules->createRoutine($this->workspace, $this->owner, ['schedule' => ['every' => 'hour', 'time' => '09:15'], 'credit_cap' => 5] + $form, 'Europe/Paris', 'hourly-ok');
        self::assertSame([3600, '15'], [$hourly['payload']['interval_seconds'], (new \DateTimeImmutable('@' . $hourly['next_at']))->format('i')]);
    }

    public function testThePlanCapsActiveRoutinesAndRunsPerDay(): void
    {
        $plan = new \Billing\Domain\Entities\PlanEntity(new \Billing\Domain\ValueObjects\Title('Routines'), new \Billing\Domain\ValueObjects\Price(0), \Billing\Domain\ValueObjects\BillingCycle::MONTHLY);
        $plan->setConfig(new \Billing\Domain\ValueObjects\PlanConfig(['routines' => ['max_active' => 1, 'max_runs_per_day' => 1]]));
        $this->workspace->subscribe(new \Billing\Domain\Entities\SubscriptionEntity($this->workspace, $plan->getSnapshot()));
        $this->workspace->setCreditCount(new CreditCount(1000));
        $missions = $this->missions();
        $triggers = new MissionTriggers($this->store, $missions, $this->access(), $this->thread());
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), $triggers);
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['automation' => ['enabled' => true], 'revision' => $row['revision']] + $row['payload'], 'auto', $this->agentId);
        $form = ['name' => 'Point', 'task' => 'Fais le point.', 'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00'], 'credit_cap' => 10];

        $first = $schedules->createRoutine($this->workspace, $this->owner, $form, 'Europe/Paris', 'first');
        try { $schedules->createRoutine($this->workspace, $this->owner, $form, 'Europe/Paris', 'second'); self::fail('Une seule routine active.'); }
        catch (MissionException $error) { self::assertSame('routine_limit_reached', $error->reason); }

        $triggers->runNow($first, $this->workspace, $this->owner, 'one');
        try { $triggers->runNow($first, $this->workspace, $this->owner, 'two'); self::fail('Une exécution par jour.'); }
        catch (MissionException $error) { self::assertSame('routine_daily_limit', $error->reason); }

        // Au rendez-vous planifié, l'exécution est sautée, pas la routine.
        $due = $this->store->get($first['id']); $due['next_at'] = time() - 1; $this->store->save($due);
        $triggers->dispatch();
        $after = $this->store->get($first['id']);
        self::assertSame('active', $after['status']);
        self::assertGreaterThan(time(), $after['next_at']);
        self::assertCount(1, iterator_to_array($this->store->all('mission', (string) $this->workspace->getId()), false));
    }

    public function testTheAdminPreparesRoutineTemplatesThatOnlyShowWithAnAutomatableAgent(): void
    {
        $templates = new \AgentWork\Application\RoutineTemplates($this->store, $this->definitions());
        $form = ['name' => 'Briefing du matin', 'description' => 'E-mails, agenda et messages.', 'task' => 'Résume ma matinée.', 'icon' => 'sun',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'weekdays', 'time' => '08:30'], 'connectors' => ['gmail']];

        $member = new UserEntity(new Email('member@example.test'), new FirstName('Bea'), new LastName('Member'));
        try { $templates->save($member, $form, 'not-admin'); self::fail(); }
        catch (MissionException $error) { self::assertSame('admin_required', $error->reason); }
        try { $templates->save($this->owner, ['icon' => 'rocket-launch'] + $form, 'bad-icon'); self::fail(); }
        catch (MissionException $error) { self::assertSame('invalid_routine_template', $error->reason); }

        $saved = $templates->save($this->owner, $form, 'briefing');
        self::assertSame(['every' => 'weekdays', 'time' => '08:30'], $saved['schedule']);
        // L'Agent du modèle n'est pas automatisable : le modèle ne s'affiche pas encore.
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['automation' => ['enabled' => false], 'revision' => $row['revision']] + $row['payload'], 'closed', $this->agentId);
        self::assertSame([], $templates->availableFor($this->workspace));
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['automation' => ['enabled' => true], 'revision' => $row['revision']] + $row['payload'], 'open', $this->agentId);
        self::assertSame(['Briefing du matin'], array_column($templates->availableFor($this->workspace), 'name'));
        // 27/10: a member the Agent is not opened to does not see its template.
        $this->workspace->addUser($member);
        self::assertSame([], $templates->availableFor($this->workspace, $member));
        self::assertSame(['Briefing du matin'], array_column($templates->availableFor($this->workspace, $this->owner), 'name'));

        $templates->archive($this->owner, $saved['id']);
        self::assertSame([], $templates->availableFor($this->workspace));
        self::assertCount(1, $templates->all(true));
    }

    public function testAChatProposalSavedFromTheRoutineFormIsActivatedOnce(): void
    {
        $missions = $this->missions();
        $schedules = new AgentSchedules($this->store, $this->access(), $this->definitions(), new MissionTriggers($this->store, $missions, $this->access(), $this->thread()));
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['automation' => ['enabled' => true], 'revision' => $row['revision']] + $row['payload'], 'auto', $this->agentId);
        $proposal = $schedules->propose($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'task' => 'Rapport IA.', 'label' => 'Rapport du lundi',
            'every' => 'week', 'first_run' => '2030-01-07T09:00'], 'ask');
        self::assertSame($this->agentId, $proposal['agent_id']);

        $routine = $schedules->createRoutine($this->workspace, $this->owner, ['proposal_id' => $proposal['id'], 'name' => 'Rapport du lundi', 'task' => 'Rapport IA.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'week', 'weekday' => 1, 'time' => '09:00'], 'credit_cap' => 12], 'Europe/Paris', 'from-chat');
        $read = $schedules->read($proposal['id'], $this->workspace, $this->owner);
        self::assertSame(['accepted', $routine['id']], [$read['status'], $read['automation']['id']]);
        // La carte du chat ne peut plus l'activer une seconde fois.
        try { $schedules->createRoutine($this->workspace, $this->owner, ['proposal_id' => $proposal['id'], 'name' => 'Bis', 'task' => 'Rapport IA.',
            'agent_id' => $this->agentId, 'schedule' => ['every' => 'day', 'time' => '09:00']], 'Europe/Paris', 'again'); self::fail(); }
        catch (MissionException $error) { self::assertSame('schedule_proposal_expired', $error->reason); }
    }

    public function testTheAdminTriesAnAgentOnTheRealEngineBeforeMakingItAutomatable(): void
    {
        $tests = new \AgentWork\Application\AgentTests($this->store, $this->missions(), $this->definitions(), $this->thread());
        $row = $this->store->get($this->agentId, 'platform');
        $this->definitions()->save($this->owner, ['automation' => ['enabled' => false, 'max_credits' => 5], 'revision' => $row['revision']] + $row['payload'], 'closed', $this->agentId);

        $member = new UserEntity(new Email('member@example.test'), new FirstName('Bea'), new LastName('Member'));
        try { $tests->launch($member, $this->workspace, $this->agentId, 'Essaie.', 'ponctuel', 'member-try'); self::fail(); }
        catch (MissionException $error) { self::assertSame('platform_administrator_required', $error->reason); }

        // « Automatisé » : une vraie exécution sans témoin, alors que l'Agent n'est pas encore automatisable.
        $estimate = $tests->estimate($this->owner, $this->agentId, 'Résume la semaine.', 'automatise', $this->workspace);
        self::assertLessThanOrEqual(5, $estimate['cap']);
        $alone = $tests->launch($this->owner, $this->workspace, $this->agentId, 'Résume la semaine.', 'automatise', 'try-alone');
        $mission = $this->store->get($alone['mission_id']);
        self::assertSame(['agent_test', AuthorizationMode::BYPASS], [$mission['payload']['created_by_trigger'], $mission['payload']['authorization_mode']]);
        self::assertStringContainsString('« Résumé : »', $mission['payload']['prompt']);
        self::assertSame($alone['conversation_id'], $mission['payload']['conversation_id']);

        // « Long » : interactif, sans plafond fixe (le budget s'étend avec le solde).
        $long = $this->store->get($tests->launch($this->owner, $this->workspace, $this->agentId, 'Prépare un dossier complet.', 'long', 'try-long')['mission_id']);
        self::assertSame(['manual', true], [$long['payload']['created_by_trigger'], $long['payload']['auto_budget']]);

        self::assertSame(['long', 'automatise'], array_column($tests->history($this->owner, $this->agentId), 'mode'));
    }

    private function thread(): AutomationThread
    {
        $items = $this->createMock(LibraryItemRepositoryInterface::class);
        $items->method('ofId')->willReturn($this->conversation);

        return new AutomationThread($this->store, $items, $this->createMock(EntityManagerInterface::class));
    }

    private function missions(?\AgentWork\Application\McpForAgents $mcp = null): MissionService
    {
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $access = $this->access(); $runtime = $this->runtime();

        return new MissionService($this->store, $access, $runtime, $this->createMock(MissionBillingInterface::class), $models,
            new MissionConfigurations($this->store, $access, $runtime), agentDefinitions: $this->definitions($models), mcp: $mcp);
    }

    public function testAMemberLaunchesOnlyTheAgentsOpenedToTheirPositionAndTheAgentKnowsIt(): void
    {
        // Trou n°3 : un Agent que le propriétaire n'a pas réglé est refusé aux membres.
        $member = $this->member = new UserEntity(new Email('media@example.test'), new FirstName('Bob'), new LastName('Media'));
        $this->workspace->addUser($member);
        $input = ['agent_id' => $this->agentId, 'prompt' => 'Une note.', 'authorization_mode' => AuthorizationMode::MANUAL];
        self::assertSame([], $this->definitions()->availableFor($this->workspace, $member));
        try { $this->missions()->create($this->workspace, $member, $input, 'refused'); self::fail(); }
        catch (MissionException $error) { self::assertSame('agent_not_open_to_you', $error->reason); }

        $position = '0b7e2a4c-6c1f-4d7e-9a51-2f3c8d9e1a10';
        $this->definitions()->audience()->save($this->workspace, $this->owner, [
            'positions' => [['id' => $position, 'name' => 'Media buyer', 'description' => 'Achète les espaces.']],
            'members' => [(string) $member->getId() => $position],
            'agents' => [$this->agentId => ['positions' => [$position]]],
        ], [$this->agentId]);

        $mission = $this->missions()->create($this->workspace, $member, $input, 'allowed');
        self::assertStringContainsString('« Media buyer »: Achète les espaces.', $mission['payload']['configuration']['instructions']);
        // 27/10: and the workspace's positions with who holds them.
        self::assertStringContainsString("- « Media buyer » : Achète les espaces. — Bob Media", $mission['payload']['configuration']['instructions']);
    }

    public function testAJobKnowsWhetherSomeoneIsWatchingIt(): void
    {
        // Connector tools set to « ask » are left out of a run nobody watches (n°2, 21/10).
        $chat = $this->missions()->create($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'prompt' => 'Une note.'], 'watched', 'chat');
        $bench = $this->missions()->create($this->workspace, $this->owner, ['agent_id' => $this->agentId, 'prompt' => 'Une note.'], 'unwatched', 'agent_test');

        self::assertFalse($chat['payload']['configuration']['unattended']);
        self::assertTrue($bench['payload']['configuration']['unattended']);
    }

    public function testDeletingAnAgentRemovesItsRoutinesAndCanEraseItsJobs(): void
    {
        // 26/09 : l'administration supprime un Agent sans passer par un développeur.
        $mission = $this->missions()->create($this->workspace, $this->owner,
            ['agent_id' => $this->agentId, 'prompt' => 'Une note.', 'authorization_mode' => AuthorizationMode::MANUAL], 'job');
        $ws = (string) $this->workspace->getId(); $me = (string) $this->owner->getId();
        $mandate = $this->store->create('mandate', $ws, $me, 'mandate', [], status: 'active');
        $routine = $this->store->create('trigger', $ws, $me, 'routine', ['mission' => ['agent_id' => $this->agentId], 'mandate_id' => $mandate['id']], status: 'active');

        $result = $this->definitions()->delete($this->owner, $this->agentId, true);

        self::assertSame(['deleted' => true, 'missions' => 1, 'routines' => 1], $result);
        try { $this->definitions()->read($this->owner, $this->agentId); self::fail(); }
        catch (MissionException $error) { self::assertSame('mission_resource_not_found', $error->reason); }
        self::assertSame('deleted', $this->store->get($routine['id'])['status']);
        self::assertSame('revoked', $this->store->get($mandate['id'])['status']);
        $erased = $this->store->get($mission['id']);
        self::assertTrue($erased['payload']['delete_requested']);
        self::assertCount(1, $this->store->list('cleanup', $ws, $mission['id']));
    }

    public function testANewMissionStartsAtOnceAndAFailedStartIsLeftToTheDispatcher(): void
    {
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $access = $this->access(); $runtime = $this->runtime();
        $launcher = $this->createMock(\AgentWork\Infrastructure\Temporal\MissionWorkflowLauncher::class);
        $missions = new MissionService($this->store, $access, $runtime, $this->createMock(MissionBillingInterface::class), $models,
            new MissionConfigurations($this->store, $access, $runtime), agentDefinitions: $this->definitions($models), launcher: $launcher);
        $input = ['agent_id' => $this->agentId, 'prompt' => 'Une note.', 'authorization_mode' => AuthorizationMode::MANUAL];
        $started = [];
        $launcher->method('start')->willReturnCallback(function (string $run) use (&$started) {
            $started[] = $run;
            if (count($started) > 1) { throw new \RuntimeException('TEMPORAL_SUBMISSION_UNAVAILABLE'); }
        });

        $mission = $missions->create($this->workspace, $this->owner, $input, 'start-now');
        $run = $this->store->list('run', (string) $this->workspace->getId(), $mission['id'])[0];
        self::assertSame([$run['id']], $started);

        // The same request replayed creates nothing and starts nothing.
        $missions->create($this->workspace, $this->owner, $input, 'start-now');
        self::assertCount(1, $started);

        // Temporal unreachable: the mission exists all the same, for the dispatcher to start.
        $other = $missions->create($this->workspace, $this->owner, $input, 'start-later');
        self::assertCount(2, $started);
        self::assertSame('queued', $other['status']);
    }

    public function testTheWorkspaceMcpConnectionsJoinOnlyAnAgentThatAcceptsThem(): void
    {
        \Tests\Support\ConnectorsFixture::allowConnectors($this->workspace);
        $fixture = new \Tests\Support\ConnectorsFixture($this->createMock(\Mcp\Domain\Repositories\ConnectorRepositoryInterface::class));
        $mcp = $fixture->agents;
        $connection = $fixture->connection($this->workspace, $this->owner, 'CRM');
        $id = (string) $connection->getId()->getValue();
        $input = ['agent_id' => $this->agentId, 'prompt' => 'Liste les projets.', 'authorization_mode' => AuthorizationMode::MANUAL,
            // A caller cannot hand its own connections to the mission.
            'mcp_connections' => [['id' => $id, 'name' => 'injecté']]];

        // An Agent that does not accept MCP connections launches without them and calls nobody.
        $mission = $this->missions($mcp)->create($this->workspace, $this->owner, $input, 'no-mcp');
        self::assertArrayNotHasKey('mcp_connections', $mission['payload']['configuration']);

        // An Agent that accepts them takes the person's connections, and nothing the caller sent.
        $definition = $this->definitions()->read($this->owner, $this->agentId);
        $this->definitions()->save($this->owner, ['mcp' => ['accepts' => true]] + $definition, 'agent-mcp', $this->agentId);
        $mission = $this->missions($mcp)->create($this->workspace, $this->owner, $input, 'with-mcp');
        self::assertSame([['id' => $id, 'name' => 'CRM']], $mission['payload']['configuration']['mcp_connections']);

        // 28/09 : the chat's list of Agents names the connection each one will have (an error here silently dropped the whole list).
        self::assertStringContainsString('Can use: CRM (MCP).', (string) $this->provider($mcp)->instructionsFor($this->message('Liste les projets.')));

        // 28/09 : « Quand ne pas le proposer » reaches the chat with the Agent.
        $definition = $this->definitions()->read($this->owner, $this->agentId);
        $this->definitions()->save($this->owner, ['avoid' => 'Un document écrit, même sur la vidéo.'] + $definition, 'agent-avoid', $this->agentId);
        self::assertStringContainsString('Not for: Un document écrit, même sur la vidéo.', (string) $this->provider()->instructionsFor($this->message('Un livre blanc.')));

        // A custom header travels in neither engine's vault: the launch says so instead of dropping it.
        $fixture->connections->remove($connection);
        $id = (string) $fixture->connection($this->workspace, $this->owner, 'CRM', ['X-Api-Key' => 'secret'])->getId()->getValue();
        try { $this->missions($mcp)->create($this->workspace, $this->owner, $input, 'header'); self::fail(); }
        catch (MissionException $e) { self::assertSame('mcp_connection_provider_unsupported:' . $id, $e->reason); }
    }

    private function message(string $text, ?array $request = null): MessageEntity
    {
        $message = MessageEntity::userMessage($this->conversation, new Content($text), $this->owner, new Model('agent-v1'), new CreditCount(0));
        if ($request !== null) { $message->addMeta('agent_request', $request); }

        return $message;
    }

    private function provider(?\AgentWork\Application\McpForAgents $mcp = null): AgentToolProvider
    {
        $access = $this->access();
        $runtime = $this->runtime();
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $definitions = $this->definitions($models);
        $missions = new MissionService($this->store, $access, $runtime, $this->createMock(MissionBillingInterface::class), $models,
            new MissionConfigurations($this->store, $access, $runtime), agentDefinitions: $definitions);

        return new AgentToolProvider($runtime, $definitions, new MissionPreparations($this->store, $access, $definitions), $missions, $this->store, access: $access, mcp: $mcp);
    }

    private function definitions(?WorkspaceModelAccessService $models = null): AgentDefinitions
    {
        return new AgentDefinitions($this->store, new AgentComposition($this->runtime(), $this->store), $models);
    }

    private function runtime(): RuntimeProfile
    {
        return new RuntimeProfile(['enabled' => true, 'stage' => 'recette', 'workspace_ids' => [(string) $this->workspace->getId()],
            'max_concurrent_missions' => 5, 'worker_concurrency' => 1, 'poll_seconds' => 1, 'max_mission_seconds' => 60,
            'models' => ['agent-v1' => $this->profile()]], $this->store);
    }

    private function profile(): array
    {
        $profile = ['provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Rends compte.', 'tools' => [],
            'environment' => ['type' => 'none'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('agent-v1', $profile)];

        return $profile;
    }

    private function access(): MissionAccess
    {
        $conversation = $this->conversation;
        $page = $this->page;
        $owner = $this->owner;
        $workspace = $this->workspace;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn (string $class, mixed $id) => match (true) {
            $class === UserEntity::class && (string) $id === (string) $owner->getId() => $owner,
            $class === UserEntity::class && (string) $id === (string) $this->member?->getId() => $this->member,
            $class === WorkspaceEntity::class && (string) $id === (string) $workspace->getId() => $workspace,
            $class === AbstractLibraryItemEntity::class && (string) $id === (string) $conversation->getId() => $conversation,
            $class === AbstractLibraryItemEntity::class && $page !== null && (string) $id === (string) $page->getId() => $page,
            default => null,
        });
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));

        return new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($this->store, $em, $membership));
    }
}
