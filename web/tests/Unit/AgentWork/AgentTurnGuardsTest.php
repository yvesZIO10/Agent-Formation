<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use AgentWork\Application\ConnectionGrants;
use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionMembership;
use AgentWork\Application\MissionService;
use AgentWork\Application\MissionUploads;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Assistant\Domain\Entities\AssistantEntity;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\ValueObjects\Name;
use Assistant\Domain\ValueObjects\Status;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size as FileSize;
use File\Domain\ValueObjects\Storage as FileStorage;
use File\Domain\ValueObjects\Url as FileUrl;
use AgentWork\Application\MissionBillingInterface;
use AgentWork\Application\MissionConfigurations;
use AgentWork\Infrastructure\RuntimeProfile;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Les gardes d'un tour agent : qui peut suivre une demande déjà lancée, ce
 * que le navigateur voit, et ce que la suppression de la conversation fait
 * au travail qu'elle portait.
 */
final class AgentTurnGuardsTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $owner;
    private UserEntity $colleague;
    private WorkspaceEntity $workspace;
    private AssistantEntity $assistant;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }

        $this->store = new MissionStore($db);

        $this->owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Alice'),
            new LastName('Owner')
        );
        $this->colleague = new UserEntity(
            new Email('colleague@example.test'),
            new FirstName('Bruno'),
            new LastName('Membre')
        );

        $this->workspace = $this->owner->getCurrentWorkspace();
        $this->workspace->addUser($this->colleague);

        $this->assistant = new AssistantEntity(new Name('Analyste'));
        $this->assistant->setOwner($this->workspace, $this->owner);
    }

    // ---------------------------------------------------------------- A5 ----

    public function testAnAssistantSharedWithTheWorkspaceIsUsableByAColleague(): void
    {
        $this->assistant->setVisibility(Visibility::WORKSPACE);
        $version = $this->publishedConfiguration();

        $resolved = $this->configurations()->resolve(
            $version['id'],
            $this->workspace,
            $this->colleague
        );

        self::assertSame($version['id'], $resolved['id']);
    }

    public function testAPrivateAssistantKeepsItsConfigurationToItsAuthor(): void
    {
        $this->assistant->setVisibility(Visibility::PRIVATE);
        $version = $this->publishedConfiguration();

        // L'auteur reste servi.
        self::assertSame(
            $version['id'],
            $this->configurations()->resolve($version['id'], $this->workspace, $this->owner)['id']
        );

        $this->expectException(MissionException::class);
        $this->expectExceptionMessage('configuration_not_found');

        $this->configurations()->resolve($version['id'], $this->workspace, $this->colleague);
    }

    public function testAWithdrawnAssistantStopsLendingItsConfiguration(): void
    {
        $this->assistant->setVisibility(Visibility::WORKSPACE);
        $this->assistant->setStatus(Status::INACTIVE);
        $version = $this->publishedConfiguration();

        $this->expectException(MissionException::class);
        $this->expectExceptionMessage('configuration_not_found');

        $this->configurations()->resolve($version['id'], $this->workspace, $this->colleague);
    }

    // ---------------------------------------------------------------- A7 ----

    // ---------------------------------------------------------------- B8 ----

    public function testAColleagueReadsTheKnowledgeOfAnAssistantSharedWithThem(): void
    {
        $this->assistant->setVisibility(Visibility::WORKSPACE);
        $unit = $this->knowledgeUnit();

        $resolved = $this->access($this->entityManager())->sources(
            [[
                'type' => 'data_unit',
                'id' => (string) $unit->getId(),
                'assistant' => (string) $this->assistant->getId(),
            ]],
            $this->workspace,
            $this->colleague
        );

        self::assertCount(1, $resolved);
    }

    public function testNamingAnAssistantDoesNotOpenADocumentItDoesNotCarry(): void
    {
        $this->assistant->setVisibility(Visibility::WORKSPACE);
        $stranger = new FileUnitEntity($this->knowledgeFile('ailleurs.txt'));
        $stranger->setOwner($this->workspace, $this->owner);

        $this->expectException(MissionException::class);
        $this->expectExceptionMessage('source_access_revoked');

        $this->access($this->entityManager($stranger))->sources(
            [[
                'type' => 'data_unit',
                'id' => (string) $stranger->getId(),
                'assistant' => (string) $this->assistant->getId(),
            ]],
            $this->workspace,
            $this->colleague
        );
    }

    public function testAPrivateAssistantKeepsItsKnowledgeToItsAuthor(): void
    {
        $this->assistant->setVisibility(Visibility::PRIVATE);
        $unit = $this->knowledgeUnit();

        $this->expectException(MissionException::class);
        $this->expectExceptionMessage('source_access_revoked');

        $this->access($this->entityManager())->sources(
            [[
                'type' => 'data_unit',
                'id' => (string) $unit->getId(),
                'assistant' => (string) $this->assistant->getId(),
            ]],
            $this->workspace,
            $this->colleague
        );
    }

    private function knowledgeUnit(): FileUnitEntity
    {
        $unit = new FileUnitEntity($this->knowledgeFile('note.txt'));
        $unit->setOwner($this->workspace, $this->owner);
        $this->assistant->addDataUnit($unit);

        return $unit;
    }

    private function knowledgeFile(string $name): FileEntity
    {
        return new FileEntity(
            new FileStorage('private'),
            new ObjectKey('assistant/' . $name),
            new FileUrl(),
            new FileSize(10)
        );
    }

    // --------------------------------------------------------------- D24 ----

    // ------------------------------------------------------------ fixtures --

    /** Une version publiée par le mode agent de cet assistant. */
    private function publishedConfiguration(): array
    {
        $profile = new RuntimeProfile($this->profileConfig());

        return (new MissionConfigurations($this->store, $this->access($this->entityManager()), $profile))
            ->publish(
                $this->workspace,
                $this->owner,
                [
                    'scope' => 'assistant',
                    'assistant_id' => (string) $this->assistant->getId(),
                    'title' => 'Analyste',
                    'definition' => [
                        'model' => 'agent-v1',
                        'instructions' => 'Travaille en français.',
                        'sources' => [],
                        'tools' => [],
                    ],
                ],
                'version-1'
            );
    }

    private function configurations(): MissionConfigurations
    {
        $em = $this->entityManager();

        return new MissionConfigurations(
            $this->store,
            $this->access($em),
            new RuntimeProfile($this->profileConfig())
        );
    }

    /** Une capacité qualifiée, avec les tarifs que le runtime exige. */
    private function profileConfig(): array
    {
        $profile = [
            'label' => 'Agent documentaire',
            'qualified' => true,
            'instructions' => 'Rends compte de ton travail.',
            'tools' => [],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0],
        ];

        $profile['qualification'] = [
            'kind' => 'real',
            'passed' => true,
            'evidence' => 'local-qualification',
            'fingerprint' => RuntimeProfile::combination('agent-v1', $profile),
        ];

        return [
            'enabled' => true,
            'stage' => 'recette',
            'workspace_ids' => [(string) $this->workspace->getId()],
            'max_concurrent_missions' => 1,
            'worker_concurrency' => 1,
            'poll_seconds' => 1,
            'max_mission_seconds' => 60,
            'models' => ['agent-v1' => $profile],
        ];
    }


    private function entityManager(?AbstractDataUnitEntity $extra = null): EntityManagerInterface
    {
        $users = [
            (string) $this->owner->getId() => $this->owner,
            (string) $this->colleague->getId() => $this->colleague,
        ];

        $assistant = $this->assistant;

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(
            function (string $class, mixed $id) use ($users, $assistant, $extra) {
                if ($class === UserEntity::class) {
                    return $users[(string) $id] ?? null;
                }

                if ($class === AssistantEntity::class) {
                    return (string) $id === (string) $assistant->getId() ? $assistant : null;
                }

                foreach ([...$assistant->getDataset(), ...($extra === null ? [] : [$extra])] as $unit) {
                    if ((string) $unit->getId() === (string) $id) { return $unit; }
                }

                return null;
            }
        );

        return $em;
    }

    private function access(EntityManagerInterface $em): MissionAccess
    {
        // L'entité est finale : Bruno reçoit une vraie adhésion active.
        $memberships = $this->createMock(WorkspaceMembershipRepositoryInterface::class);
        $memberships->method('findForWorkspaceAndUser')->willReturn(
            new WorkspaceMembershipEntity(
                $this->workspace,
                $this->colleague,
                WorkspaceMembershipRole::EDITOR
            )
        );

        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);

        $missionMembership = new MissionMembership($em, $memberships);

        return new MissionAccess(
            $em,
            new AccessDecisionService($grants, new AccessResourceDescriptorFactory()),
            $missionMembership,
            new ConnectionGrants($this->store, $em, $missionMembership)
        );
    }
}
