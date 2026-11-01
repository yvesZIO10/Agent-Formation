<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionSourceEvents;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderLinkEntity};
use WorkFolder\Domain\ValueObjects\{WorkFolderLinkType, WorkFolderType};

final class MissionSourceEventsTest extends TestCase
{
    public function testCommittedFolderDocumentEmitsOneVersionedEventAndMissionOutputIsIgnored(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$owner, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Projet', $owner);
        $document = \Tests\Support\Fixtures::document($workspace, $owner, 'Document confirmé');
        $generated = \Tests\Support\Fixtures::document($workspace, $owner, 'Livrable de mission');
        $generated->addMeta('agent_mission_id', 'mission');
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, $document->getId(), $owner);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn (string $class, mixed $id) => match ((string) $id) {
            (string) $document->getId() => $document,
            (string) $generated->getId() => $generated,
            default => null,
        });
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()]]);
        $events = new MissionSourceEvents($store, $profile, $em);

        $events->folderLink($link); $events->folderLink($link);
        $rows = $store->list('trigger_event', (string) $workspace->getId());
        self::assertCount(1, $rows);
        self::assertSame('folder.document_added', $rows[0]['payload']['type']);
        self::assertSame((string) $link->getId(), $rows[0]['payload']['version']);
        self::assertSame((string) $document->getId(), $rows[0]['payload']['source']['id']);

        $generatedLink = new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, $generated->getId(), $owner);
        $events->folderLink($generatedLink);
        self::assertCount(1, $store->list('trigger_event', (string) $workspace->getId()));
    }
}
