<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMembership, MissionExcerpts};
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\{ArtifactEntity, ConversationEntity, DocumentEntity};
use Ai\Domain\ValueObjects\{ArtifactFormat, Content, Model, Title};
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
final class MissionExcerptsTest extends TestCase
{
    private function service(DocumentEntity|ArtifactEntity $document): MissionExcerpts
    {
        $em = $this->createMock(EntityManagerInterface::class); $em->method('find')->willReturn($document);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $store = new MissionStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        return new MissionExcerpts($access, $this->createMock(FileService::class), $this->createMock(DocumentReader::class));
    }
    public function testPreviewCannotBeUsedAfterDocumentChanges(): void
    {
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $document = new DocumentEntity($workspace, $user, new Model('test'), new Title('Source'));
        $document->setContent(new Content('Bonjour été !'));
        $service = $this->service($document);
        $preview = $service->preview($workspace, $user, ['source' => ['type' => 'library_item', 'id' => (string) $document->getId()], 'offset' => 8, 'length' => 3]);
        self::assertSame('été', $preview['text']); self::assertSame('été', $service->content($document, $preview['excerpt']));
        $document->setContent(new Content('Bonjour hiver !'));
        $this->expectExceptionMessage('excerpt_source_changed'); $service->content($document, $preview['excerpt']);
    }
    public function testOtherWorkspaceCannotPreviewSource(): void
    {
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        [$other, $otherWorkspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $document = new DocumentEntity($workspace, $user, new Model('test'), new Title('Source'));
        $document->setContent(new Content('Confidentiel'));
        $this->expectExceptionMessage('source_access_revoked');
        $this->service($document)->preview($otherWorkspace, $other, ['source' => ['type' => 'library_item', 'id' => (string) $document->getId()]]);
    }

    public function testSeveralConfirmedPartsRemainOneBoundedSelection(): void
    {
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $document = new DocumentEntity($workspace, $user, new Model('test'), new Title('Source'));
        $document->setContent(new Content('alpha bravo charlie delta'));
        $service = $this->service($document);
        $preview = $service->preview($workspace, $user, ['source' => ['type' => 'library_item', 'id' => (string) $document->getId()],
            'parts' => [['offset' => 0, 'length' => 5], ['offset' => 20, 'length' => 5]]]);
        self::assertCount(2, $preview['excerpts']);
        self::assertSame("alpha\n\n[…]\n\ndelta", $preview['text']);
        self::assertSame($preview['text'], $service->content($document, $preview['excerpts']));
    }

    public function testAgentCanReadAnEditedChatCanvasAsItsNextSource(): void
    {
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $conversation = new ConversationEntity($workspace, $user);
        $canvas = new ArtifactEntity($workspace, $user, new Model('test'), 'agent-report', new Title('rapport.md'),
            ArtifactFormat::MARKDOWN, new Content('Version corrigée dans le Canvas'), conversation: $conversation);
        $service = $this->service($canvas);
        $preview = $service->preview($workspace, $user, ['source' => ['type' => 'library_item', 'id' => (string) $canvas->getId()],
            'offset' => 0, 'length' => 7]);
        self::assertSame('Version', $preview['text']);
    }
}
