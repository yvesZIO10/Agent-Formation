<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Identity\MicrosoftWorkspaceAuthorizationSynchronizer;
use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Microsoft\Application\Security\MicrosoftWorkspaceSessionContext;
use Microsoft\Application\Security\MicrosoftWorkspaceSessionGuard;
use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftAuthorizationTest extends TestCase
{
    public function testGroupObjectIdsSynchronizeWorkspaceRoleAndNeverPlatformAdmin(): void
    {
        [$workspace, $connection, $identity] = $this->fixture();
        $groupId = new MicrosoftObjectId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        $binding = new MicrosoftGroupRoleBindingEntity($workspace, $connection, $groupId, WorkspaceMembershipRole::EDITOR);
        $repository = $this->memoryMembershipRepository();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::atLeastOnce())->method('persist');

        $membership = (new MicrosoftWorkspaceAuthorizationSynchronizer($repository, $em))->synchronize(
            $identity,
            new MicrosoftOidcClaims(
                $connection->getTenantId(),
                $identity->getObjectId(),
                ['Avatawork.User', 'ADMIN'],
                [$groupId],
                null,
                null,
                null,
            ),
            [$binding],
        );

        self::assertNotNull($membership);
        self::assertSame(WorkspaceMembershipRole::EDITOR, $membership->getRole());
        self::assertFalse($identity->getUser()->isAdmin());
        self::assertTrue($workspace->hasUser($identity->getUser()));
    }

    public function testRemovedGroupRevokesMembershipAndSessionVersionImmediately(): void
    {
        [$workspace, $connection, $identity] = $this->fixture();
        $repository = $this->memoryMembershipRepository();
        $em = $this->createStub(EntityManagerInterface::class);
        $sync = new MicrosoftWorkspaceAuthorizationSynchronizer($repository, $em);
        $group = new MicrosoftObjectId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        $binding = new MicrosoftGroupRoleBindingEntity($workspace, $connection, $group, WorkspaceMembershipRole::VIEWER);
        $membership = $sync->synchronize(
            $identity,
            new MicrosoftOidcClaims($connection->getTenantId(), $identity->getObjectId(), ['Avatawork.User'], [$group], null, null, null),
            [$binding],
        );
        self::assertNotNull($membership);
        $sessionVersion = $identity->getUser()->getSessionVersion();

        self::assertNull($sync->synchronize(
            $identity,
            new MicrosoftOidcClaims($connection->getTenantId(), $identity->getObjectId(), ['Avatawork.User'], [], null, null, null),
            [$binding],
        ));
        self::assertFalse($membership->isActive());
        self::assertFalse($workspace->hasUser($identity->getUser()));
        self::assertGreaterThan($sessionVersion, $identity->getUser()->getSessionVersion());
    }

    public function testReturningMicrosoftUserIsReturnedToTheScopedWorkspace(): void
    {
        [$workspace, $connection, $identity] = $this->fixture();
        $repository = $this->memoryMembershipRepository();
        $synchronizer = new MicrosoftWorkspaceAuthorizationSynchronizer(
            $repository,
            $this->createStub(EntityManagerInterface::class),
        );
        $group = new MicrosoftObjectId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        $binding = new MicrosoftGroupRoleBindingEntity(
            $workspace,
            $connection,
            $group,
            WorkspaceMembershipRole::MANAGER,
        );
        $claims = new MicrosoftOidcClaims(
            $connection->getTenantId(),
            $identity->getObjectId(),
            ['Avatawork.User'],
            [$group],
            null,
            null,
            null,
        );

        $synchronizer->synchronize($identity, $claims, [$binding]);
        $otherOwner = new UserEntity(
            new Email('other@example.test'),
            new FirstName('Other'),
            new LastName('Owner'),
        );
        $identity->getUser()->setCurrentWorkspace(
            $otherOwner->createWorkspace(new Name('Unrelated')),
        );

        $synchronizer->synchronize($identity, $claims, [$binding]);

        self::assertSame($workspace, $identity->getUser()->getCurrentWorkspace());
    }

    public function testWorkspaceSessionGuardRejectsNextCheckpointAfterEmergencyRevocation(): void
    {
        [$workspace, $connection, $identity] = $this->fixture();
        $connection->activate();
        $membership = new WorkspaceMembershipEntity(
            $workspace,
            $identity->getUser(),
            WorkspaceMembershipRole::MANAGER,
            \Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin::MICROSOFT,
            $connection,
        );
        $context = new MicrosoftWorkspaceSessionContext(
            $identity->getId(),
            $workspace->getId(),
            $connection->getId(),
            $identity->getAuthzVersion(),
            $membership->getAuthzVersion(),
            $connection->getAuthzVersion(),
            $workspace->getAuthzVersion(),
        );
        $identities = $this->createStub(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceAndId')->willReturn($identity);
        $connections = $this->createStub(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('findForWorkspaceAndId')->willReturn($connection);
        $memberships = $this->createStub(WorkspaceMembershipRepositoryInterface::class);
        $memberships->method('findForWorkspaceAndUser')->willReturn($membership);
        $workspaces = $this->createStub(WorkspaceRepositoryInterface::class);
        $workspaces->method('ofId')->willReturn($workspace);
        $guard = new MicrosoftWorkspaceSessionGuard($identities, $connections, $memberships, $workspaces);
        $guard->assertValid($identity->getUser(), $context);

        $connection->revoke();
        $this->expectException(MicrosoftAuthenticationException::class);
        $guard->assertValid($identity->getUser(), $context);
    }

    /** @return array{WorkspaceEntity,MicrosoftTenantConnectionEntity,MicrosoftWorkspaceIdentityEntity} */
    private function fixture(): array
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->activate();
        $user = UserEntity::microsoftManaged(new FirstName('Managed'), new LastName('User'));
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $workspace,
            $connection,
            $user,
            new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
        );
        return [$workspace, $connection, $identity];
    }

    private function memoryMembershipRepository(): WorkspaceMembershipRepositoryInterface
    {
        return new class implements WorkspaceMembershipRepositoryInterface {
            private ?WorkspaceMembershipEntity $membership = null;
            public function add(WorkspaceMembershipEntity $membership): void
            {
                $this->membership = $membership;
            }
            public function findForWorkspaceAndUser(Id $workspaceId, Id $userId): ?WorkspaceMembershipEntity
            {
                return $this->membership;
            }
            public function findMicrosoftMembership(WorkspaceEntity $workspace, UserEntity $user, MicrosoftTenantConnectionEntity $connection): ?WorkspaceMembershipEntity
            {
                return $this->membership;
            }
        };
    }
}
