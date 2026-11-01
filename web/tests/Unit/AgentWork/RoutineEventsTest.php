<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionSourceEvents;
use AgentWork\Application\RoutineEvents;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Trou n°12: what else starts a routine, and how far up the folders it reaches. */
final class RoutineEventsTest extends TestCase
{
    public function testEachNewEventIsEmittedOnceWithItsFolderAndThoseAboveIt(): void
    {
        [$store, $events, $workspace, $owner, $em] = $this->setUpEvents();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $owner);
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site', $owner))->setParent($client);

        // A transcript linked to the project: a document added, and a meeting transcribed.
        $transcript = $this->transcript($workspace, $owner);
        $em->method('find')->willReturn($transcript);
        $events->folderLink(new WorkFolderLinkEntity($project, WorkFolderLinkType::LIBRARY_ITEM, $transcript->getId(), $owner));

        $presentation = new ClientPresentationEntity($workspace, $owner, $project, 'Maquettes V2');
        $events->presentationReviewed($presentation, ClientPresentationEntity::REVIEW_APPROVED, '');
        $events->presentationReviewed($presentation, ClientPresentationEntity::REVIEW_CHANGES_REQUESTED, 'Le logo plus grand');

        $task = new WorkFolderTaskEntity($project, 'Livrer la maquette', Fixtures::document($workspace, $owner, 'Livrer'), $owner);
        $task->setStatus(WorkFolderTaskStatus::DONE);
        $events->taskCompleted($task);
        $events->taskCompleted($task);

        $events->folderCreated($project);
        $events->folderCreated($client);

        $rows = $store->list('trigger_event', (string) $workspace->getId());
        $types = array_map(static fn (array $row): string => $row['payload']['type'], $rows);
        sort($types);
        self::assertSame([
            'folder.created', 'folder.document_added', 'meeting.transcribed',
            'presentation.approved', 'presentation.changes_requested', 'task.completed',
        ], $types, 'once each; a top folder created has no parent to tell');

        $byType = array_column(array_map(static fn (array $row): array => [$row['payload']['type'], $row['payload']], $rows), 1, 0);
        self::assertSame([(string) $project->getId(), (string) $client->getId()], $byType['task.completed']['folders']);
        self::assertSame((string) $client->getId(), $byType['folder.created']['folder_id'], 'heard by the parent');
        self::assertSame('Le logo plus grand', $byType['presentation.changes_requested']['context']['message']);
    }

    /** 27/10: where Agents are off, events are still kept, for a process waiting for one. */
    public function testAnEventIsKeptEvenWhereAgentsAreOff(): void
    {
        [$store, , $workspace, $owner, $em] = $this->setUpEvents();
        $events = new MissionSourceEvents($store, new RuntimeProfile(['enabled' => false]), $em);
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $owner);
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site', $owner))->setParent($client);
        $task = new WorkFolderTaskEntity($project, 'Livrer', Fixtures::document($workspace, $owner, 'Livrer'), $owner);
        $task->setStatus(WorkFolderTaskStatus::DONE);

        $events->taskCompleted($task);

        self::assertCount(1, $store->list('trigger_event', (string) $workspace->getId()));
    }

    /** 27/10: the folders a work structure creates are heard like folders created by hand. */
    public function testFoldersAWorkStructureCreatesAreHeard(): void
    {
        [$store, $events, $workspace, $owner, $em] = $this->setUpEvents();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $owner);
        $phase = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Cadrage', $owner))->setParent($client);
        $em->method('find')->willReturnCallback(static fn (string $class, $id) => (string) $id === (string) $phase->getId() ? $phase : null);

        $events->workSystemApplied(['folders' => [['id' => (string) $phase->getId()], ['id' => '01a00000-0000-7000-8000-000000000000']]]);

        $rows = $store->list('trigger_event', (string) $workspace->getId());
        self::assertSame(['folder.created'], array_map(static fn (array $row): string => $row['payload']['type'], $rows));
        self::assertSame((string) $client->getId(), $rows[0]['payload']['folder_id']);
    }

    public function testAClientRoutineHearsItsProjectsButNotItsNeighbours(): void
    {
        $routine = static fn (string $folder): string => $folder;
        $event = ['payload' => ['type' => 'task.completed', 'folder_id' => 'project', 'folders' => ['project', 'client', 'team']]];
        $events = new RoutineEvents();

        self::assertTrue($events->reaches($routine('client'), $event));
        self::assertTrue($events->reaches($routine('project'), $event));
        self::assertFalse($events->reaches($routine('other-client'), $event));
        // An event from before n°12 knows only its own folder.
        self::assertTrue($events->reaches($routine('project'), ['payload' => ['folder_id' => 'project']]));
        self::assertFalse($events->reaches($routine('client'), ['payload' => ['folder_id' => 'project']]));
    }

    public function testTheRunGetsWhatStartedItAndAMissionOutcomeAddsNothing(): void
    {
        [$owner] = Fixtures::userAndWorkspace();
        $events = new RoutineEvents();
        $input = ['prompt' => 'Prépare la facture.', 'sources' => [['type' => 'work_folder', 'id' => 'client']]];
        $event = ['payload' => [
            'type' => 'presentation.approved', 'source' => ['type' => 'work_folder', 'id' => 'project'],
            'context' => ['title' => 'Maquettes V2'],
        ]];

        $run = $events->intoRun($input, $event, $owner);
        self::assertSame('project', $run['sources'][0]['id']);
        self::assertStringContainsString('approving the presentation “Maquettes V2”', $run['prompt']);
        self::assertSame($input, $events->intoRun($input, ['payload' => ['type' => 'mission.succeeded']], $owner));
    }

    /** @return array{0:MissionStore,1:MissionSourceEvents,2:\Workspace\Domain\Entities\WorkspaceEntity,3:\User\Domain\Entities\UserEntity,4:EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject} */
    private function setUpEvents(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()]]);

        return [$store, new MissionSourceEvents($store, $profile, $em), $workspace, $owner, $em];
    }

    private function transcript($workspace, $owner): TranscriptionEntity
    {
        return new TranscriptionEntity(
            $workspace,
            $owner,
            new FileEntity(new Storage('local'), new ObjectKey('tests/meeting.wav'), new Url('https://example.test/meeting.wav'), new Size(128)),
            new Title('Réunion de lancement'),
            new Transcription('Bonjour à tous.', 'fr', 1.5, [['text' => 'Bonjour à tous.', 'start' => 0.0, 'end' => 1.5]]),
            new Model('whisper-1')
        );
    }
}
