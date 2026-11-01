<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionInputs, MissionMembership};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Entities\{ArtifactEntity, ConversationEntity, DocumentEntity};
use Ai\Domain\ValueObjects\{ArtifactFormat, Content, Model, Title};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** Une photo confiée à un Agent qui génère se désigne par son identifiant, même trop lourde pour être vue. */
final class MissionInputsMediaTest extends TestCase
{
    public function testAnEditedChatCanvasIsMountedAsTheAgentInput(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $canvas = new ArtifactEntity($workspace, $user, new Model('test'), 'agent-report', new Title('rapport.md'),
            ArtifactFormat::MARKDOWN, new Content('Texte corrigé dans le Canvas'), conversation: new ConversationEntity($workspace, $user));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) {
            UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => $canvas,
        });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $inputs = new MissionInputs($access, $this->createMock(FileService::class), $store, new AgentsClient(new MockHttpClient(), 'test'));
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'canvas-source', [
            'sources' => [['type' => 'library_item', 'id' => (string) $canvas->getId()]], 'collaborators' => [],
            'configuration' => ['tools' => [], 'profile' => ['environment' => ['type' => 'anthropic_hosted']]],
        ], null, 'running');
        $inputs->validate($mission);
        $mounted = $inputs->files($mission);
        self::assertCount(1, $mounted);
        self::assertSame('Texte corrigé dans le Canvas', base64_decode($mounted[0]['data']));
    }

    public function testAHeavyReferencePhotoIsGivenByItsIdInsteadOfFailingTheWork(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);

        $bytes = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 900000);
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class);
        $file->method('getSize')->willReturn(new \File\Domain\ValueObjects\Size(strlen($bytes)));
        $photo = new DocumentEntity($workspace, $user, new Model('uploaded-document'), new Title('robe-wax.png'));
        $photo->attachFile($file);
        $photo->addMeta('agent_input_mime', 'image/png');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => $photo });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturn($bytes);
        $inputs = new MissionInputs($access, $files, $store, new AgentsClient(new MockHttpClient(), 'test'));

        $mission = fn (array $tools) => $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm-' . count($tools), [
            'sources' => [['type' => 'library_item', 'id' => (string) $photo->getId()]], 'collaborators' => [],
            'configuration' => ['tools' => $tools, 'profile' => ['capabilities' => ['images' => true], 'environment' => ['type' => 'anthropic_hosted']]]], null, 'running');

        $parts = $inputs->messageContent($mission(['generate_image']), 'Fais porter la robe au mannequin');
        self::assertSame(['input_text', 'input_text'], array_column($parts, 'type'), 'la photo n’est pas envoyée à voir, elle est nommée');
        self::assertStringContainsString('« robe-wax.png » (image/png, non affichée ici) : ' . $photo->getId(), $parts[1]['text']);

        // Un Agent qui ne génère pas ne saurait qu'en faire : la demande reste refusée.
        try { $inputs->validate($mission([])); self::fail(); }
        catch (MissionException $error) { self::assertSame('image_requires_smaller_version', $error->reason); }
    }
}
