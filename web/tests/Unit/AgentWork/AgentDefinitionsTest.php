<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentComposition, AgentDefinitions, AgentManagedResources};
use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;

final class AgentDefinitionsTest extends TestCase
{
    private MissionStore $store;
    private AgentDefinitions $agents;
    private $admin;
    private $workspace;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }

        $this->store = new MissionStore($db);
        [$this->admin, $this->workspace] = Fixtures::userAndWorkspace();
        $this->admin->setRole(Role::ADMIN);
        $profile = ['provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [],
            'environment' => ['type' => 'none'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('gpt-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'gpt-agent', ['model' => 'gpt-agent', 'profile' => $profile], status: 'published');
        $this->agents = new AgentDefinitions($this->store, new AgentComposition(new RuntimeProfile(['models' => ['gpt-agent' => $profile]], $this->store), $this->store));
    }

    public function testAdministratorCanCreateListReadAndUpdateAnAgent(): void
    {
        $created = $this->agents->save($this->admin, [
            'name' => 'Agent recette',
            'usage' => 'Préparer une recette de tests et vérifier les résultats.',
            'provider' => Provider::OPENAI,
            'model' => 'gpt-agent',
            'instructions' => 'Prépare la recette.',
            'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]),
            'status' => 1,
        ], 'create-agent');

        self::assertSame('Agent recette', $created['name']);
        self::assertSame(Provider::OPENAI, $created['provider']);
        self::assertSame([], $created['resources']);
        self::assertSame('gpt-agent', $created['execution_profile']['model']);
        self::assertSame($created['id'], $this->agents->resolveForMission($created['id'])['id']);
        self::assertSame([[
            'id' => $created['id'], 'name' => 'Agent recette', 'usage' => 'Préparer une recette de tests et vérifier les résultats.', 'avoid' => '', 'description' => '', 'role' => '', 'avatar' => null,
            'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'modes' => AuthorizationMode::OFFERED, 'default_mode' => AuthorizationMode::MANUAL, 'workspace_ids' => [], 'connectors' => [], 'mcp' => ['accepts' => false], 'automation' => ['enabled' => true, 'max_credits' => null, 'hourly' => false], 'asks_budget' => false, 'dreams' => false,
        ]], $this->agents->available());
        self::assertCount(1, $this->agents->all($this->admin));
        self::assertSame($created['id'], $this->agents->read($this->admin, $created['id'])['id']);

        $updated = $this->agents->save($this->admin, [
            'name' => 'Agent recette Claude',
            'provider' => Provider::ANTHROPIC,
            'model' => 'claude-agent',
            'instructions' => 'Prépare et vérifie la recette.',
            'resources' => ['skill:document'],
            'environment' => null,
            'status' => 0,
            'revision' => $created['revision'],
        ], 'update-agent', $created['id']);

        self::assertSame('Agent recette Claude', $updated['name']);
        self::assertSame(0, $updated['status']);
        self::assertGreaterThan($created['revision'], $updated['revision']);
    }

    public function testANewProfileOfTheModelIsTakenUpByItsActiveAgents(): void
    {
        // Recette t07 (30/09) : republier un profil arrêtait les routines de ses Agents jusqu'à un réenregistrement à la main.
        $base = ['usage' => 'Préparer une recette.', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'X.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']])];
        $active = $this->agents->save($this->admin, $base + ['name' => 'Actif', 'status' => 1], 'active');
        $idle = $this->agents->save($this->admin, $base + ['name' => 'En pause', 'status' => 0], 'idle');
        foreach ($this->store->all('runtime_profile', 'platform') as $row) { $profile = $row['payload']['profile']; }
        $profile['instructions'] = 'Recette, version 2.';
        $profile['qualification']['fingerprint'] = RuntimeProfile::combination('gpt-agent', $profile);
        foreach ($this->store->all('runtime_profile', 'platform') as $row) { $row['status'] = 'retired'; $this->store->save($row); }
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'gpt-agent-v2', ['model' => 'gpt-agent', 'profile' => $profile], status: 'published');
        try { $this->agents->resolveForMission($active['id']); self::fail('the new profile must be taken up'); }
        catch (MissionException $e) { self::assertSame('agent_republication_required', $e->reason); }

        self::assertSame(['republished' => ['Actif'], 'failed' => []], $this->agents->republishModel($this->admin, 'gpt-agent', 'v2'));
        self::assertSame($active['id'], $this->agents->resolveForMission($active['id'])['id']);
        self::assertSame($idle['revision'], $this->agents->read($this->admin, $idle['id'])['revision'], 'an Agent set aside is left alone');
    }

    public function testTheAgentKeepsToItsWorkspacesModesAndActions(): void
    {
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);
        $agent = $this->agents->save($this->admin, [
            'name' => 'Rapports', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'Rédige.',
            'resources' => [], 'environment' => $environment, 'status' => true, 'description' => 'Rédige des rapports.',
            'modes' => [AuthorizationMode::MANUAL, AuthorizationMode::PLAN], 'default_mode' => AuthorizationMode::PLAN,
            'workspace_ids' => ['00000000-0000-0000-0000-00000000abcd'],
        ], 'scoped-agent');

        // Hors de ses espaces, l'Agent n'est ni proposé ni lançable.
        self::assertSame([], $this->agents->availableFor($this->workspace));
        try { $this->agents->resolveForMission($agent['id'], $this->workspace); self::fail('Un espace hors périmètre a lancé l’agent.'); }
        catch (MissionException $error) { self::assertSame('agent_not_available', $error->reason); }

        $definition = $this->store->get($agent['id'], 'platform')['payload'];
        self::assertSame(AuthorizationMode::PLAN, AgentDefinitions::authorizationMode($definition, null, false));
        self::assertSame(AuthorizationMode::MANUAL, AgentDefinitions::authorizationMode($definition, AuthorizationMode::MANUAL, false));
        foreach ([[AuthorizationMode::BYPASS, false, 'authorization_mode_not_allowed'], [null, true, 'agent_unattended_not_allowed']] as [$mode, $unattended, $reason]) {
            try { AgentDefinitions::authorizationMode($definition, $mode, $unattended); self::fail('Un mode interdit est passé.'); }
            catch (MissionException $error) { self::assertSame($reason, $error->reason); }
        }

        // Ouvert à tous, il redevient proposé ; une action inconnue du modèle est refusée.
        $open = $this->agents->save($this->admin, ['workspace_ids' => [], 'revision' => $agent['revision']] + $agent, 'open-agent', $agent['id']);
        self::assertSame($open['id'], $this->agents->availableFor($this->workspace)[0]['id']);
        $this->expectExceptionMessage('agent_tool_unavailable');
        $this->agents->save($this->admin, ['tools' => ['send_everything'], 'revision' => $open['revision']] + $open, 'tool-agent', $open['id']);
    }

    public function testAnAgentMayDropAnEngineToolButNotAddAnUnqualifiedOne(): void
    {
        $search = ['type' => 'web_search'];
        $profile = ['provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'native_tools' => [$search],
            'environment' => ['type' => 'none'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('gpt-search', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'gpt-search', ['model' => 'gpt-search', 'profile' => $profile], status: 'published');
        $composition = new AgentComposition(new RuntimeProfile(['models' => ['gpt-search' => $profile]], $this->store), $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);
        $tool = 'native_tool:' . MissionStore::fingerprint([Provider::OPENAI, $search]);

        // Sans la recherche web : restriction couverte par la preuve du profil.
        $reduced = $composition->compileAdministrative('gpt-search', [], $environment);
        self::assertSame([], $reduced['native_tools']);
        self::assertSame(RuntimeProfile::combination('gpt-search', $profile), $reduced['qualification']['reduced_from']);
        self::assertSame($search, $composition->compileAdministrative('gpt-search', [$tool], $environment)['native_tools'][0]);

        // Une ressource publiée ailleurs que dans ce profil demande une qualification.
        $managed = (new AgentManagedResources($this->store))->publish($this->admin, [
            'name' => 'Recherche restreinte', 'kind' => 'native_tool', 'provider' => Provider::OPENAI,
            'definition' => ['type' => 'web_search', 'allowed_domains' => ['example.org']],
        ], 'managed-search');
        $this->expectExceptionMessage('agent_composition_test_required');
        $composition->compileAdministrative('gpt-search', ['managed:' . $managed['id']], $environment);
    }

    /** Décision du 27/09 : compétences et collaborateurs s'ajoutent sans requalifier le modèle, le moteur les accepte à l'enregistrement. */
    public function testAnAgentMayAddSkillsThatTheEngineChecksWhenItIsSaved(): void
    {
        $resources = new AgentManagedResources($this->store);
        $sandbox = ['type' => 'sandbox', 'name' => 'rapport-agence', 'archive' => str_repeat('a', 64), 'version' => str_repeat('a', 12)];
        $skill = $resources->publish($this->admin, ['name' => 'rapport-agence', 'kind' => 'skill', 'provider' => 'all', 'definition' => ['name' => 'rapport-agence', 'sha256' => 'x',
            'targets' => [Provider::OPENAI => $sandbox]]], 'skill');
        $collaborator = $resources->publish($this->admin, ['name' => 'Relecteur', 'kind' => 'collaborator', 'provider' => Provider::OPENAI,
            'definition' => ['type' => 'specialist', 'model' => 'gpt-agent', 'instructions' => 'Relis.']], 'collaborator');
        $composition = new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);

        $profile = $composition->compileAdministrative('gpt-agent', ['managed:' . $skill['id'] . '@' . Provider::OPENAI], $environment);
        self::assertSame([$sandbox], $profile['environment']['skills']);
        self::assertArrayHasKey('composed_from', $profile['qualification']);

        try { $composition->compileAdministrative('gpt-agent', ['managed:' . $collaborator['id']], $environment); self::fail(); }
        catch (MissionException $e) { self::assertSame('collaborators_need_claude', $e->reason); }

        // Sans moteur pour vérifier, l'Agent n'est pas enregistré.
        $this->expectExceptionMessage('provider_adapter_unavailable');
        $this->agents->save($this->admin, ['name' => 'Rapports', 'usage' => 'Rédiger des rapports clients mis en forme.', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent',
            'instructions' => 'Rédige.', 'resources' => ['managed:' . $skill['id'] . '@' . Provider::OPENAI], 'environment' => $environment, 'status' => 1], 'rapports');
    }

    public function testAClaudeAgentKeepsTheReadToolWhenItHasSkills(): void
    {
        $toolset = ['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true]];
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'native_tools' => [$toolset], 'anthropic' => ['skills' => []],
            'environment' => ['type' => 'anthropic_hosted'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'web_search' => 0, 'cache_write_5m' => 1, 'cache_write_1h' => 1, 'runtime_second' => 0, 'credits_per_usd' => 100]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'claude-agent', ['model' => 'claude-agent', 'profile' => $profile], status: 'published');
        $skill = (new AgentManagedResources($this->store))->publish($this->admin, ['name' => 'Word', 'kind' => 'skill', 'provider' => Provider::ANTHROPIC,
            'definition' => ['type' => 'anthropic', 'skill_id' => 'docx', 'version' => 'skver_1']], 'docx');
        $composition = new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, ['type' => 'anthropic_hosted']]);
        $tools = 'native_tool:' . MissionStore::fingerprint([Provider::ANTHROPIC, $toolset]);

        self::assertSame('docx', $composition->compileAdministrative('claude-agent', [$tools, 'managed:' . $skill['id']], $environment)['anthropic']['skills'][0]['skill_id']);
        $this->expectExceptionMessage('skills_need_engine_tools');
        $composition->compileAdministrative('claude-agent', ['managed:' . $skill['id']], $environment);
    }

    public function testAClaudeAgentCarriesItsOwnFinalGrid(): void
    {
        // t14, 28/09 : la grille finale n'existait que dans le profil partagé d'un modèle.
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'anthropic' => ['skills' => []],
            'environment' => ['type' => 'anthropic_hosted'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'web_search' => 0, 'cache_write_5m' => 1, 'cache_write_1h' => 1, 'runtime_second' => 0, 'credits_per_usd' => 100]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'claude-agent', ['model' => 'claude-agent', 'profile' => $profile], status: 'published');
        $agents = new AgentDefinitions($this->store, new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store));
        $base = ['name' => 'Studio', 'provider' => Provider::ANTHROPIC, 'model' => 'claude-agent', 'instructions' => 'Réalise.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, ['type' => 'anthropic_hosted']]), 'status' => true];

        $agent = $agents->save($this->admin, $base + ['outcome' => ['rubric' => 'Le produit est identique sur tous les plans.', 'max_iterations' => 2]], 'graded');
        self::assertSame(['rubric' => 'Le produit est identique sur tous les plans.', 'max_iterations' => 2], $agent['execution_profile']['profile']['anthropic']['outcome']);
        // The launch recompiles the profile: the grid must not look like a stale composition.
        self::assertSame($agent['execution_profile']['profile']['anthropic']['outcome'], $agents->resolveForMission($agent['id'])['execution_profile']['profile']['anthropic']['outcome']);
        // An empty grid means none.
        self::assertArrayNotHasKey('outcome', $agents->save($this->admin, $base + ['outcome' => ['rubric' => '  ']], 'ungraded')['execution_profile']['profile']['anthropic']);
        // OpenAI has no such grid.
        $this->expectExceptionMessage('invalid_agent_definition');
        $this->agents->save($this->admin, ['name' => 'X', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'X.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]), 'status' => true, 'outcome' => ['rubric' => 'X']], 'openai-graded');
    }

    public function testAClaudeAgentMayBeClosedToItsOwnSites(): void
    {
        // 09/10 : sans liste, l'Agent a tout le web ; avec, son bac à sable et ses outils web s'y tiennent.
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'anthropic' => ['skills' => []],
            'environment' => ['type' => 'anthropic_hosted'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'web_search' => 0, 'cache_write_5m' => 1, 'cache_write_1h' => 1, 'runtime_second' => 0, 'credits_per_usd' => 100]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'claude-agent', ['model' => 'claude-agent', 'profile' => $profile], status: 'published');
        $agents = new AgentDefinitions($this->store, new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store));
        $base = ['name' => 'Analyste', 'provider' => Provider::ANTHROPIC, 'model' => 'claude-agent', 'instructions' => 'Cherche.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, ['type' => 'anthropic_hosted']]), 'status' => true];

        $agent = $agents->save($this->admin, $base + ['allowed_hosts' => ['INSEE.fr', ' *.worldbank.org ', 'insee.fr', '']], 'closed');
        self::assertSame(['insee.fr', '*.worldbank.org'], $agent['allowed_hosts']);
        self::assertSame(['type' => 'limited', 'allowed_hosts' => ['insee.fr', '*.worldbank.org'], 'allow_mcp_servers' => true], $agent['execution_profile']['profile']['environment']['config']['networking']);
        self::assertSame($agent['execution_profile']['profile'], $agents->resolveForMission($agent['id'])['execution_profile']['profile'], 'the launch recompiles the same profile');
        self::assertArrayNotHasKey('config', $agents->save($this->admin, $base + ['allowed_hosts' => []], 'open')['execution_profile']['profile']['environment']);
        foreach (['https://insee.fr', 'insee.fr/stats', 'insee.fr:443', 'localhost'] as $bad) {
            try { $agents->save($this->admin, $base + ['allowed_hosts' => [$bad]], 'bad-' . md5($bad)); self::fail($bad); }
            catch (\AgentWork\Domain\MissionException $e) { self::assertSame('invalid_allowed_hosts', $e->reason, $bad); }
        }
    }

    public function testDefinitionRejectsUnsupportedProviderAndInvalidResources(): void
    {
        $this->expectException(MissionException::class);
        $this->agents->save($this->admin, [
            'name' => 'Agent', 'provider' => 'other', 'model' => 'model',
            'instructions' => '', 'resources' => [['bad']],
        ], 'invalid-agent');
    }

    public function testTheAgentHasARoleAndAFaceStoredAsAnAddress(): void
    {
        $input = ['name' => 'Rapports', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'Rédige.', 'resources' => [], 'status' => 0];
        $saved = $this->agents->save($this->admin, $input + ['role' => 'Rédacteur', 'avatar' => 'https://cdn.example.test/a.webp'], 'face');
        self::assertSame(['Rédacteur', 'https://cdn.example.test/a.webp'], [$saved['role'], $saved['avatar']]);

        // Une image brute ne passe que par l'API d'administration, qui la stocke d'abord.
        $this->expectException(MissionException::class);
        $this->agents->save($this->admin, $input + ['avatar' => 'iVBORw0KGgo='], 'raw-face');
    }

    public function testActiveDefinitionRejectsAWithdrawnResourceOrModel(): void
    {
        $this->expectExceptionMessage('agent_model_not_available');
        $this->agents->save($this->admin, [
            'name' => 'Agent', 'provider' => Provider::OPENAI, 'model' => 'withdrawn', 'instructions' => 'Test.',
            'resources' => [], 'environment' => 'environment:missing', 'status' => true,
        ], 'withdrawn-model');
    }

    public function testEditingAResourceCreatesAnImmutableSuccessor(): void
    {
        $resources = new AgentManagedResources($this->store);
        $first = $resources->publish($this->admin, [
            'name' => 'Documents', 'kind' => 'skill', 'provider' => Provider::ANTHROPIC,
            'workspace_ids' => ['00000000-0000-0000-0000-000000000001'],
            'definition' => ['type' => 'anthropic', 'skill_id' => 'documents', 'version' => '1'],
        ], 'resource-first');
        $second = $resources->save($this->admin, [
            'name' => 'Documents v2', 'kind' => 'skill', 'provider' => Provider::ANTHROPIC,
            'workspace_ids' => $first['workspace_ids'], 'revision' => $first['revision'],
            'definition' => ['type' => 'anthropic', 'skill_id' => 'documents', 'version' => '2'],
        ], 'resource-second', $first['id']);

        self::assertNotSame($first['id'], $second['id']);
        // A skill's earlier version stays usable until each Agent moves on (27/09); it is offered as replaced.
        self::assertSame('published', $this->store->get($first['id'], 'platform')['status']);
        self::assertSame($first['id'], $second['previous_version_id']);
        self::assertSame($first['workspace_ids'], $second['workspace_ids']);
    }

    public function testNonAdministratorCannotManageAgents(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $this->expectExceptionMessage('platform_administrator_required');
        $this->agents->all($user);
    }
}
