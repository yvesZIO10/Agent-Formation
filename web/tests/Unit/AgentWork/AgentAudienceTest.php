<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentAudience;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Trou n°3 : l'Agent que le propriétaire n'a pas réglé reste caché ; il l'ouvre par poste ou par personne. */
final class AgentAudienceTest extends TestCase
{
    private const AGENT = 'agent-media';
    private const POSITION = '0b7e2a4c-6c1f-4d7e-9a51-2f3c8d9e1a10';

    private AgentAudience $audience;
    private UserEntity $owner;
    private UserEntity $member;
    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->audience = new AgentAudience(new MissionStore($db));
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $this->workspace = $this->owner->getCurrentWorkspace();
        $this->member = new UserEntity(new Email('media@example.test'), new FirstName('Bob'), new LastName('Media'));
        $this->workspace->addUser($this->member);
    }

    public function testAnAgentTheOwnerHasNotSetIsHiddenFromMembersButNotFromTheOwner(): void
    {
        self::assertFalse($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertTrue($this->audience->allows($this->workspace, $this->owner, self::AGENT));
    }

    public function testTheOwnerOpensAnAgentToAPositionAndTheAgentKnowsIt(): void
    {
        $this->save(['positions' => [self::POSITION]]);

        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertSame(['name' => 'Media buyer', 'description' => 'Achète les espaces.'],
            $this->audience->positionOf($this->workspace, $this->member));
    }

    public function testTheOwnerCanOpenAnAgentToOnePersonOnly(): void
    {
        $this->save(['users' => [(string) $this->member->getId()]], members: []);

        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertNull($this->audience->positionOf($this->workspace, $this->member));
    }

    public function testAnAgentOpenedToAllMembersReachesEvenSomeoneWithoutAPosition(): void
    {
        $this->save(['all' => true], members: []);

        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
    }

    public function testAnAgentOpenedToAnotherPositionStaysHidden(): void
    {
        $this->save(['positions' => []]);

        self::assertFalse($this->audience->allows($this->workspace, $this->member, self::AGENT));
    }

    /** 26/10: a whole team, that is whoever reads its folder; a team deleted since opens nothing. */
    public function testAnAgentOpenedToATeamReachesWhoeverReadsTheTeamsFolder(): void
    {
        $team = new WorkFolderEntity($this->workspace, WorkFolderType::TEAM, 'BU Enosis', $this->owner);
        $outsider = new UserEntity(new Email('out@example.test'), new FirstName('Cleo'), new LastName('Out'));
        $this->workspace->addUser($outsider);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        foreach (['filterByWorkspace', 'filterByType', 'filterNotTrashed'] as $method) {
            $folders->method($method)->willReturnSelf();
        }
        $folders->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$team]));
        $folders->method('ofId')->willReturnCallback(static fn (Id $id): WorkFolderEntity => $id->equals($team->getId())
            ? $team : throw new \RuntimeException('not found'));
        $access = $this->createMock(WorkFolderAccessControl::class);
        $access->method('isGranted')->willReturnCallback(
            fn (Permission $permission, UserEntity $user): bool => $user === $this->member,
        );
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->audience = new AgentAudience(new MissionStore($db), $folders, $access);

        self::assertSame([['id' => (string) $team->getId(), 'name' => 'BU Enosis']], $this->audience->teams($this->workspace));
        $this->save(['teams' => [(string) $team->getId(), '01a00000-0000-7000-8000-000000000000']], members: []);

        self::assertSame([(string) $team->getId()], $this->audience->settings($this->workspace)['agents'][self::AGENT]['teams']);
        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertFalse($this->audience->allows($this->workspace, $outsider, self::AGENT));

        $team->trash($this->owner);
        self::assertFalse($this->audience->allows($this->workspace, $this->member, self::AGENT));

        // 27/10: without the real folder rules, a team opens nothing (a bare control said « every member »).
        $team->restore();
        $bare = new AgentAudience(new MissionStore($db), $folders);
        $bare->save($this->workspace, $this->owner, [
            'positions' => [], 'members' => [], 'agents' => [self::AGENT => ['teams' => [(string) $team->getId()]]],
        ], [self::AGENT]);
        self::assertFalse($bare->allows($this->workspace, $this->member, self::AGENT));
    }

    public function testOnlyTheOwnerSetsPositions(): void
    {
        $this->expectExceptionObject(new MissionException('workspace_owner_required', 403));
        $this->audience->save($this->workspace, $this->member, ['positions' => []], [self::AGENT]);
    }

    public function testAnAgentNotOpenedToTheWorkspaceIsRefused(): void
    {
        $this->expectExceptionObject(new MissionException('agent_not_available', 404));
        $this->audience->save($this->workspace, $this->owner, ['agents' => ['other' => ['positions' => []]]], [self::AGENT]);
    }

    /** @param array<string,mixed> $audience */
    private function save(array $audience, ?array $members = null): void
    {
        $this->audience->save($this->workspace, $this->owner, [
            'positions' => [['id' => self::POSITION, 'name' => ' Media buyer ', 'description' => 'Achète les espaces.']],
            'members' => $members ?? [(string) $this->member->getId() => self::POSITION],
            'agents' => [self::AGENT => $audience],
        ], [self::AGENT]);
    }
}
