<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
final class SourceOwnerDependencyTest extends TestCase
{
    public function testSourceOwnerIsIndexedWithoutBeingMissionParticipant(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        [$contributor, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $document = new \Ai\Domain\Entities\DocumentEntity($workspace, $contributor, new \Ai\Domain\ValueObjects\Model('test'), new \Ai\Domain\ValueObjects\Title('Source'));
        $em = $this->createMock(EntityManagerInterface::class); $em->method('find')->willReturn($document);
        $store = new MissionStore($db, $em);
        $mission = $store->create('mission', (string) $workspace->getId(), 'another-owner', 'mission', ['sources' => [['type' => 'library_item', 'id' => (string) $document->getId()]], 'collaborators' => []]);
        $mission = $store->save($mission);
        self::assertSame($mission['id'], $store->affectedMissions('user', (string) $contributor->getId())[0]['id']);
        $mission['payload']['sources'] = []; $store->save($mission);
        self::assertCount(1, $store->affectedMissions('user', (string) $contributor->getId()));
    }

    public function testConfigurationAuthorAndDelegantRemainIndexedForCrossOwnerPrivacy(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $configuration = $store->create('configuration', 'platform', 'configuration-author', 'published-profile', ['scope' => 'platform'], status: 'published');
        $delegation = $store->create('delegation', 'ws', 'connection-owner', 'delegated-account', ['actions' => ['write']], status: 'active');
        $mission = $store->create('mission', 'ws', 'mission-owner', 'mission-with-shared-configuration', [
            'sources' => [], 'collaborators' => [],
            'configuration' => ['published_version_id' => $configuration['id'], 'connections' => [['connection_id' => 'connection-1', 'delegation_id' => $delegation['id']]]],
        ]);
        $mission = $store->save($mission);
        self::assertSame($mission['id'], $store->affectedMissions('user', 'configuration-author')[0]['id']);
        self::assertSame($mission['id'], $store->affectedMissions('user', 'connection-owner')[0]['id']);
        self::assertSame($mission['id'], $store->affectedMissions('configuration', $configuration['id'])[0]['id']);
        self::assertSame($mission['id'], $store->affectedMissions('delegation', $delegation['id'])[0]['id']);
    }

    public function testServiceOwnedAuditPayloadActorsAreIndexed(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'ws', 'mission-owner', 'payload-actors', ['sources' => [], 'collaborators' => []]);
        $store->create('notification', 'ws', 'system', 'notification', ['recipient_id' => 'recipient', 'context' => ['approved_by' => 'approver']], $mission['id']);
        $store->create('vault_operation', 'ws', 'system', 'vault', ['beneficiaries' => ['beneficiary'], 'delegant_id' => 'delegant'], $mission['id']);
        $store->indexDependencies($mission);
        foreach (['recipient', 'approver', 'beneficiary', 'delegant'] as $subject) {
            self::assertSame($mission['id'], $store->affectedMissions('user', $subject)[0]['id']);
        }
    }
}
