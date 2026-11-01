<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionMembership;
use AgentWork\Domain\MissionException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** Un membre invité n'a que l'ancienne adhésion : il a droit aux Agents ; un non-membre non. */
final class MissionMembershipTest extends TestCase
{
    public function testInvitedMemberWithoutMembershipRowIsAccepted(): void
    {
        $this->membership(null)->assert($this->workspace(true), $this->user());
        $this->addToAssertionCount(1);
    }

    public function testNonMemberIsRefused(): void
    {
        try { $this->membership(null)->assert($this->workspace(false), $this->user()); self::fail(); }
        catch (MissionException $e) { self::assertSame('workspace_access_revoked', $e->reason); }
    }

    private function membership(?WorkspaceMembershipEntity $row): MissionMembership
    {
        $repo = $this->createMock(WorkspaceMembershipRepositoryInterface::class);
        $repo->method('findForWorkspaceAndUser')->willReturn($row);
        return new MissionMembership($this->createMock(EntityManagerInterface::class), $repo);
    }

    private function user(): UserEntity
    {
        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id());
        return $user;
    }

    private function workspace(bool $hasUser): WorkspaceEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id());
        $workspace->method('getOwner')->willReturn($this->user());
        $workspace->method('hasUser')->willReturn($hasUser);
        return $workspace;
    }
}
