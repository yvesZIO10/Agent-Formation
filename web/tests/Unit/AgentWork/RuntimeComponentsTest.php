<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use AgentWork\Application\RuntimeComponents;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use User\Domain\ValueObjects\Role;

final class RuntimeComponentsTest extends TestCase
{
    public function testPlatformPublishesAndPinsAnImmutableComponentVersion(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $service = new RuntimeComponents(new MissionStore($db));
        $definition = ['integrity' => 'sha256:fixture', 'attachment' => ['type' => 'inline', 'name' => 'analyse',
            'description' => 'Analyse un document.', 'source' => ['type' => 'base64', 'media_type' => 'application/zip', 'data' => base64_encode('zip-fixture')]]];
        $draft = $service->change($admin, ['action' => 'draft', 'kind' => 'skill', 'name' => 'Analyse', 'version' => '1.0.0', 'definition' => $definition], 'draft-component');
        self::assertSame('draft', $draft['status']);
        $published = $service->change($admin, ['action' => 'publish', 'component_id' => $draft['id'], 'revision' => $draft['revision'], 'reviewed' => true, 'evidence' => 'Banc local fixture'], 'publish-component');
        self::assertSame('published', $published['status']);
        $resolved = $service->resolve([['id' => $published['id'], 'kind' => 'skill', 'fingerprint' => $published['payload']['fingerprint']]]);
        self::assertSame($definition, $resolved[0]['definition']);
        $withdrawn = $service->change($admin, ['action' => 'withdraw', 'component_id' => $published['id'], 'revision' => $published['revision']], 'withdraw-component');
        self::assertSame('withdrawn', $withdrawn['status']);
        $this->expectExceptionMessage('runtime_component_not_published');
        $service->resolve([['id' => $published['id'], 'kind' => 'skill']]);
    }

    /** @dataProvider refusedNetworks */
    public function testAnUnusableNetworkPolicyIsRefusedAtPublicationNotAtRuntime(array $network): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $service = new RuntimeComponents(new MissionStore($db));

        // Une liste que le fournisseur refuserait ferait échouer la demande à sa
        // création, longtemps après la publication : elle est refusée ici.
        $this->expectExceptionMessage('invalid_runtime_network');
        $service->change($admin, ['action' => 'draft', 'kind' => 'environment', 'name' => 'Atelier', 'version' => '1.0.0',
            'definition' => ['type' => 'openai_hosted', 'network' => $network]], 'draft-network');
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function refusedNetworks(): iterable
    {
        yield 'un accès qui n’existe pas' => [['access' => 'partiel']];
        yield 'un joker' => [['access' => 'restricted', 'allowed_domains' => ['*.pypi.org']]];
        yield 'une adresse complète' => [['access' => 'restricted', 'allowed_domains' => ['https://pypi.org']]];
        yield 'un port' => [['access' => 'restricted', 'allowed_domains' => ['pypi.org:443']]];
        yield 'un nom sans point' => [['access' => 'restricted', 'allowed_domains' => ['localhost']]];
        yield 'une liste vide' => [['access' => 'restricted', 'allowed_domains' => []]];
        yield 'plus de cent domaines' => [['access' => 'restricted', 'allowed_domains' => array_map(
            static fn (int $i): string => 'h' . $i . '.example.test', range(1, 101))]];
        yield 'une liste sur un réseau ouvert' => [['access' => 'enabled', 'allowed_domains' => ['pypi.org']]];
    }

    public function testARestrictedNetworkWithRealHostsIsPublished(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $service = new RuntimeComponents(new MissionStore($db));
        $definition = ['type' => 'openai_hosted', 'network' => ['access' => 'restricted',
            'allowed_domains' => ['pypi.org', 'files.pythonhosted.org']]];

        $draft = $service->change($admin, ['action' => 'draft', 'kind' => 'environment', 'name' => 'Atelier',
            'version' => '1.0.0', 'definition' => $definition], 'draft-ok');

        self::assertSame($definition, $draft['payload']['definition']);
    }

    public function testExecutableDefinitionCannotContainASecret(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $this->expectExceptionMessage('runtime_component_secret_forbidden');
        (new RuntimeComponents(new MissionStore($db)))->change($admin, ['kind' => 'plugin', 'name' => 'Unsafe', 'version' => '1',
            'definition' => ['integrity' => 'sha256:x', 'api_key' => 'must-not-be-stored']], 'unsafe-component');
    }

    /** Un skill enregistré chez le fournisseur se référence ; un ZIP n'est plus la seule voie. */
    public function testARegisteredSkillIsReferencedAndEnvironmentVariablesAreBounded(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $service = new RuntimeComponents(new MissionStore($db));
        $publish = fn (array $row, string $key) => $service->change($admin, ['action' => 'publish', 'component_id' => $row['id'], 'revision' => $row['revision'], 'reviewed' => true, 'evidence' => 'doc officielle'], $key);

        $environment = $publish($service->change($admin, ['kind' => 'environment', 'name' => 'Hosted', 'version' => '1',
            'definition' => ['type' => 'openai_hosted', 'network' => ['access' => 'disabled'], 'env' => ['REPORT_LANG' => 'fr'], 'environment_template_id' => 'envt_123']], 'env'), 'env-pub');
        $skill = $publish($service->change($admin, ['kind' => 'skill', 'name' => 'Juridique', 'version' => '2',
            'definition' => ['integrity' => 'sha256:ref', 'reference' => ['skill_id' => 'skill_juridique', 'version' => 2]]], 'skill'), 'skill-pub');

        $profile = $service->apply([], $service->resolve([['id' => $environment['id'], 'kind' => 'environment'], ['id' => $skill['id'], 'kind' => 'skill']]));
        self::assertSame([['type' => 'skill_reference', 'skill_id' => 'skill_juridique', 'version' => 2]], $profile['environment']['skills']);
        self::assertSame(['REPORT_LANG' => 'fr'], $profile['environment']['env']);
        self::assertSame('envt_123', $profile['environment']['environment_template_id']);

        // Les noms que le fournisseur réserve sont refusés à la publication.
        foreach ([['PATH' => '/x'], ['CODEX_HOME' => '/x'], ['OPENAI_API_KEY' => 'x'], ['lower' => 'x']] as $env) {
            try { $service->change($admin, ['kind' => 'environment', 'name' => 'Bad', 'version' => '1', 'definition' => ['type' => 'openai_hosted', 'env' => $env]], 'bad-' . key($env)); self::fail('env'); }
            // Un nom qui ressemble à un secret est refusé par le garde-fou des
            // secrets, avant même la règle des variables : l'un ou l'autre suffit.
            catch (MissionException $error) { self::assertContains($error->reason, ['invalid_runtime_env', 'runtime_component_secret_forbidden']); }
        }
        $this->expectExceptionMessage('invalid_runtime_skill_reference');
        $service->change($admin, ['kind' => 'skill', 'name' => 'Bad', 'version' => '1', 'definition' => ['integrity' => 'sha256:x', 'reference' => ['skill_id' => 'ok', 'version' => 0]]], 'bad-skill');
    }

    public function testPublishedComponentsMaterializeProviderEnvironmentWithoutInternalIntegrity(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $service = new RuntimeComponents(new MissionStore($db));
        $environment = $service->change($admin, ['kind' => 'environment', 'name' => 'Hosted', 'version' => '1',
            'definition' => ['type' => 'openai_hosted', 'network' => ['access' => 'disabled']]], 'env');
        $environment = $service->change($admin, ['action' => 'publish', 'component_id' => $environment['id'], 'revision' => $environment['revision'], 'reviewed' => true, 'evidence' => 'doc officielle'], 'env-pub');
        $dependency = $service->change($admin, ['kind' => 'dependency', 'name' => 'Pandas', 'version' => '1',
            'definition' => ['integrity' => 'sha256:pandas', 'packages' => ['python' => ['pandas==2.2.3']]]], 'dep');
        $dependency = $service->change($admin, ['action' => 'publish', 'component_id' => $dependency['id'], 'revision' => $dependency['revision'], 'reviewed' => true, 'evidence' => 'doc officielle'], 'dep-pub');
        $components = $service->resolve([
            ['id' => $environment['id'], 'kind' => 'environment'], ['id' => $dependency['id'], 'kind' => 'dependency'],
        ]);
        $profile = $service->apply([], $components);
        self::assertSame('openai_hosted', $profile['environment']['type']);
        self::assertSame(['pandas==2.2.3'], $profile['environment']['packages']['python']);
        self::assertArrayNotHasKey('integrity', $profile['environment']);
        self::assertSame($profile, $service->apply([], array_reverse($components)), 'Selection order must not erase dependencies.');
    }
}
