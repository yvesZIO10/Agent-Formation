<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionArtifacts;
use File\Domain\ValueObjects\ObjectKey;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Library\DownloadLibraryFileRequestHandler;

final class MissionObjectNameTest extends TestCase
{
    public function testAccentedNamesBecomeValidStorageKeys(): void
    {
        foreach (['CV-Ingénieur-IA.pdf' => 'CV-Ingenieur-IA.pdf', 'synthèse été.md' => 'synthese-ete.md', 'Œuvre.docx' => 'OEuvre.docx', '日本.txt' => 'ri-ben.txt', '???' => 'document'] as $name => $expected) {
            $key = MissionArtifacts::objectName($name, 'document');
            self::assertSame($expected, $key);
            new ObjectKey('missions/inputs/ws/row/' . $key);
        }
    }

    public function testAFilmFromTheSandboxIsPlayableInTheThreadAndADocumentStaysPrivate(): void
    {
        // Le film monté par l'Agent se regarde dans le fil : adresse du CDN, lisible
        // sans jeton. Un autre fichier reste dans le stockage privé.
        // 23/09 : le film devient une vidéo de la Bibliothèque (Studio, sélecteur du chat, générations).
        $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $conversation = new \Ai\Domain\Entities\ConversationEntity($workspace, $user);
        $persisted = [];
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new \Doctrine\DBAL\Schema\Schema(); \AgentWork\Infrastructure\Persistence\AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new \AgentWork\Infrastructure\Persistence\MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm',
            ['session_id' => 's_1', 'configuration' => ['model' => 'test'], 'conversation_id' => (string) $conversation->getId()], null, 'running');
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(function ($class, $id) use ($user, $workspace, $conversation, &$persisted) { return match ($class) {
            \User\Domain\Entities\UserEntity::class => $user,
            \Workspace\Domain\Entities\WorkspaceEntity::class => $workspace,
            \Ai\Domain\Entities\ConversationEntity::class => $conversation,
            \Ai\Domain\Entities\ArtifactEntity::class => current(array_filter($persisted, fn ($entity) => $entity instanceof \Ai\Domain\Entities\ArtifactEntity && (string) $entity->getId() === (string) $id)) ?: null,
            default => null,
        }; });
        $membership = new \AgentWork\Application\MissionMembership($em, $this->createMock(\Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(\Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new \AgentWork\Application\MissionAccess($em, new \Access\Domain\Services\AccessDecisionService($grants, new \Access\Domain\Services\AccessResourceDescriptorFactory()), $membership, new \AgentWork\Application\ConnectionGrants($store, $em, $membership));
        $markdown = "# Rapport\n\nUne synthèse modifiable.\n";
        $revisionMarkdown = "# Rapport\n\nUne synthèse modifiable avec une recommandation.\n";
        $client = new \AgentWork\Infrastructure\OpenAi\AgentsClient(new \Symfony\Component\HttpClient\MockHttpClient(
            fn ($method, $url) => new \Symfony\Component\HttpClient\Response\MockResponse(preg_match('~/a_5(?:/|$)~', $url) ? $revisionMarkdown : (preg_match('~/a_[46](?:/|$)~', $url) ? $markdown : $mp4))
        ), 'test');
        $cdn = $this->createMock(\Shared\Infrastructure\FileSystem\CdnInterface::class);
        $cdn->method('generatePath')->willReturn('ws/film.mp4'); $cdn->method('getUrl')->willReturn('https://cdn.example.test/ws/film.mp4'); $cdn->method('getAdapterLookupKey')->willReturn('cdn');
        $cdn->expects(self::once())->method('write')->with('ws/film.mp4', $mp4);
        $private = $this->createMock(\Shared\Infrastructure\FileSystem\PrivateStorageInterface::class);
        $private->expects(self::exactly(4))->method('writeStream');
        $private->method('read')->willReturn($markdown);
        $artifacts = new MissionArtifacts($store, $access, $em, $private, $client, null, $cdn);

        $em->method('persist')->willReturnCallback(function ($entity) use (&$persisted) { $persisted[] = $entity; });

        $film = $artifacts->capture($mission, ['id' => 'a_1', 'path' => '/mnt/session/outputs/film.mp4', 'size_bytes' => strlen($mp4)]);
        self::assertSame(['video', 'https://cdn.example.test/ws/film.mp4'], [$film['payload']['kind'], $film['payload']['url']]);
        $video = array_values(array_filter($persisted, fn ($e) => $e instanceof \Ai\Domain\Entities\VideoEntity))[0];
        self::assertSame([(string) $video->getId(), $mission['id'], true], [$film['payload']['library_item_id'], $video->getMeta('agent_mission_id'), $video->getState()->isSuccess()]);
        self::assertArrayNotHasKey('document_id', $film['payload']);
        // Un fichier gardé en cours de route (keep_output) est déjà une prise : pas un second livrable.
        $store->create('kept_output', (string) $workspace->getId(), (string) $user->getId(), $mission['id'] . ':a_3', ['take_id' => 'x'], $mission['id'], 'done');
        self::assertSame([], $artifacts->capture($mission, ['id' => 'a_3', 'path' => '/mnt/session/outputs/plan1-fin.png', 'size_bytes' => 5]));
        $notes = $artifacts->capture($mission, ['id' => 'a_2', 'path' => '/mnt/session/outputs/notes.md', 'size_bytes' => strlen($mp4)]);
        self::assertArrayNotHasKey('kind', $notes['payload']);
        self::assertFalse($notes['payload']['editable']);
        self::assertStringStartsWith('/api/library/documents/', $notes['payload']['url']);
        $report = $artifacts->capture($mission, ['id' => 'a_4', 'path' => '/mnt/session/outputs/report.md', 'size_bytes' => strlen($markdown)]);
        self::assertTrue($report['payload']['editable']);
        self::assertSame(['md', 1, $report['id'], null], [$report['payload']['format'], $report['payload']['version'], $report['payload']['lineage_id'], $report['payload']['previous_artifact_id']]);
        self::assertSame(1, $report['payload']['canvas_version']);
        self::assertNotEmpty($report['payload']['canvas_artifact_id']);
        $revisionMission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm2',
            ['session_id' => 's_1', 'configuration' => ['model' => 'test'], 'conversation_id' => (string) $conversation->getId(), 'sources' => [['type' => 'library_item', 'id' => $report['payload']['canvas_artifact_id']]]], null, 'running');
        $revision = $artifacts->capture($revisionMission, ['id' => 'a_5', 'path' => '/mnt/session/outputs/report.md', 'size_bytes' => strlen($revisionMarkdown)]);
        self::assertSame([2, $report['id'], $report['id'], $report['payload']['canvas_artifact_id']],
            [$revision['payload']['version'], $revision['payload']['lineage_id'], $revision['payload']['previous_artifact_id'], $revision['payload']['source_item_id']]);
        self::assertSame([$report['payload']['canvas_artifact_id'], 2], [$revision['payload']['canvas_artifact_id'], $revision['payload']['canvas_version']]);
        $unrelatedMission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm3',
            ['session_id' => 's_1', 'configuration' => ['model' => 'test'], 'conversation_id' => (string) $conversation->getId(), 'sources' => []], null, 'running');
        $unrelated = $artifacts->capture($unrelatedMission, ['id' => 'a_6', 'path' => '/mnt/session/outputs/report.md', 'size_bytes' => strlen($markdown)]);
        self::assertSame([1, $unrelated['id'], null], [$unrelated['payload']['version'], $unrelated['payload']['lineage_id'], $unrelated['payload']['previous_artifact_id']]);
        $direct = $artifacts->rendered($revisionMission, 'direct', 'rapport-final.md', $markdown);
        self::assertTrue($direct['payload']['editable']);
        self::assertSame($markdown, end($persisted)->getContent()->value);
        $legacy = $store->create('artifact', (string) $workspace->getId(), (string) $user->getId(), 'old-report',
            ['path' => 'ancien-rapport.md', 'object_key' => 'missions/old/ancien-rapport.md', 'size_bytes' => strlen($markdown)], $mission['id'], 'done');
        $opened = $artifacts->ensureCanvas($mission, $legacy);
        self::assertSame(1, $opened['version']);
        self::assertSame($opened['id'], $store->get($legacy['id'])['payload']['canvas_artifact_id']);
        self::assertSame($opened, $artifacts->ensureCanvas($mission, $legacy), 'L’ouverture répétée ne recrée pas le Canvas.');
        $documents = array_values(array_filter($persisted, fn ($e) => $e instanceof \Ai\Domain\Entities\DocumentEntity));
        self::assertSame($markdown, end($documents)->getContent()->value);
    }

    public function testTheDownloadKeepsTheAccentedNameOfTheFile(): void
    {
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $document = fn (string $title) => new \Ai\Domain\Entities\DocumentEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('m'), new \Ai\Domain\ValueObjects\Title($title));

        self::assertSame('synthèse.md', DownloadLibraryFileRequestHandler::filename($document('synthèse.md'), 'synthese.md'));
        // Un titre libre ne devient pas un nom de fichier.
        self::assertSame('synthese.md', DownloadLibraryFileRequestHandler::filename($document('Compte rendu de la réunion'), 'synthese.md'));
    }
}
