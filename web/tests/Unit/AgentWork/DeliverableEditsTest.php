<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\DeliverableEdits;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;
final class DeliverableEditsTest extends TestCase
{
    public function testThePersonsFirstEditOfADeliverableIsRecordedOnce(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $workspaceId = (string) new Id();
        $mission = $store->create('mission', $workspaceId, 'owner', 'm', ['created_by_trigger' => 'chat'], status: 'succeeded');
        $canvas = $store->create('artifact', $workspaceId, 'owner', 'a1', ['path' => 'note.md'], $mission['id'], 'done');
        $documentId = (string) new Id();
        $edited = $store->create('artifact', $workspaceId, 'owner', 'a2', ['path' => 'rapport.md', 'document_id' => $documentId], $mission['id'], 'done');
        $edits = new DeliverableEdits($store);

        // Edited in the chat's Canvas: the Canvas document names its deliverable.
        $edits->record($this->item($workspaceId, (string) new Id(), ['agent_mission_id' => $mission['id'], 'agent_artifact_id' => $canvas['id']]));
        $first = $store->get($canvas['id'])['payload']['edited_at'];
        self::assertIsInt($first);
        // Edited again later: the first edit stays.
        $edits->record($this->item($workspaceId, (string) new Id(), ['agent_mission_id' => $mission['id'], 'agent_artifact_id' => $canvas['id']]));
        self::assertSame($first, $store->get($canvas['id'])['payload']['edited_at']);

        // Edited in the editor: found through its document.
        $edits->record($this->item($workspaceId, $documentId, ['agent_mission_id' => $mission['id']]));
        self::assertArrayHasKey('edited_at', $store->get($edited['id'])['payload']);

        // Any other document is none of its business.
        $edits->record($this->item($workspaceId, (string) new Id(), []));
    }

    private function item(string $workspaceId, string $id, array $meta): AbstractLibraryItemEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id($workspaceId));
        $item = $this->createMock(AbstractLibraryItemEntity::class);
        $item->method('getMeta')->willReturnCallback(fn (?string $key = null) => $meta[$key] ?? null);
        $item->method('getWorkspace')->willReturn($workspace);
        $item->method('getId')->willReturn(new Id($id));
        return $item;
    }
}
