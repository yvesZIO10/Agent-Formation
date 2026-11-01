<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentComposition, AgentManagedResources};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;

/** Les ressources administrées que les Agents de /admin/agents composent. */
final class AgentResourcesTest extends TestCase
{
    private MissionStore $store;
    private $user;
    private $workspace;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
        [$this->user, $this->workspace] = Fixtures::userAndWorkspace();
        $this->user->setRole(Role::ADMIN);
    }

    private function runtime(): RuntimeProfile
    {
        $p = ['qualified' => true, 'instructions' => 'Travaille en français.', 'tools' => [], 'environment' => ['type' => 'none'],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $p['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture-real-proof', 'fingerprint' => RuntimeProfile::combination('agent-v1', $p)];
        return new RuntimeProfile(['enabled' => true, 'stage' => 'recette', 'workspace_ids' => [(string) $this->workspace->getId()], 'max_concurrent_missions' => 2, 'worker_concurrency' => 1, 'poll_seconds' => 1, 'max_mission_seconds' => 60, 'models' => ['agent-v1' => $p]]);
    }

    public function testMalformedSpecialistSkillsAreRejectedBeforeCataloguePublication(): void
    {
        $this->expectExceptionMessage('pinned_skill_version_required');
        (new AgentManagedResources($this->store))->publish($this->user, ['name' => 'Specialist', 'kind' => 'collaborator', 'provider' => 'anthropic_managed_agents',
            'definition' => ['type' => 'specialist', 'model' => 'claude-model', 'skills' => ['bad-shape']]], 'invalid-skill');
    }

    public function testManagedResourcesDoNotAcceptEmbeddedSecrets(): void
    {
        $this->expectExceptionMessage('resource_secrets_use_connection');
        (new AgentManagedResources($this->store))->publish($this->user, ['name' => 'Tools', 'kind' => 'native_tool', 'provider' => 'anthropic_managed_agents',
            'definition' => ['type' => 'agent_toolset_20260401', 'headers' => ['Authorization' => 'do-not-store']]], 'resource-secret');
    }

    public function testManagedResourcesAreVersionedAndScoped(): void
    {
        $resources = new AgentManagedResources($this->store);
        $a = $resources->publish($this->user, ['name' => 'Word', 'kind' => 'skill', 'provider' => 'anthropic_managed_agents', 'workspace_ids' => [(string) $this->workspace->getId()],
            'definition' => ['type' => 'anthropic', 'skill_id' => 'docx', 'version' => '1']], 'resource-1');
        $b = $resources->publish($this->user, ['name' => 'Word', 'kind' => 'skill', 'provider' => 'anthropic_managed_agents', 'previous_version_id' => $a['id'],
            'definition' => ['type' => 'anthropic', 'skill_id' => 'docx', 'version' => '2']], 'resource-2');
        self::assertNotSame($a['payload']['version'], $b['payload']['version']);
        self::assertSame('1', $this->store->get($a['id'])['payload']['definition']['version']);
        [$other, $workspace] = Fixtures::userAndWorkspace();
        $catalogue = (new AgentComposition($this->runtime(), $this->store))->catalogue($workspace, $other);
        self::assertNotContains('managed:' . $a['id'], array_column($catalogue, 'id'));
        self::assertContains('managed:' . $b['id'], array_column($catalogue, 'id'));
    }

    public function testSpecialistSkillsAreSelectableThroughCatalogueReferences(): void
    {
        $p = ['provider' => 'anthropic_managed_agents', 'qualified' => true, 'environment' => ['type' => 'anthropic_hosted'], 'tools' => [],
            'credits' => array_fill_keys(['input', 'cached_input', 'output', 'cache_write_5m', 'cache_write_1h', 'runtime_second', 'web_search', 'credits_per_usd'], 1),
            'anthropic' => ['agents' => [['type' => 'specialist', 'model' => 'claude-test', 'instructions' => 'Original', 'skills' => [['type' => 'anthropic', 'skill_id' => 'docx', 'version' => '123']]]]]];
        $p['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-test', $p)];
        $config = ['enabled' => true, 'stage' => 'recette', 'workspace_ids' => [(string) $this->workspace->getId()], 'max_concurrent_missions' => 2, 'worker_concurrency' => 1, 'poll_seconds' => 1, 'max_mission_seconds' => 60, 'models' => ['claude-test' => $p]];
        $catalogue = (new AgentComposition(new RuntimeProfile($config), $this->store))->catalogue($this->workspace, $this->user);
        $member = array_values(array_filter($catalogue, fn ($r) => $r['kind'] === 'collaborator'))[0];
        self::assertContains($member['settings']['skills'][0], array_column($catalogue, 'id'));
    }
}
