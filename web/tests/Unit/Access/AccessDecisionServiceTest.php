<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\AccessScope;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\PublicationState;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role as PlatformRole;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AccessDecisionServiceTest extends TestCase
{
    /** @dataProvider roleCapabilityProvider */
    public function testRoleCapabilityMatrix(string $role, array $allowed): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = $this->member('matrix-' . $role . '@example.test', $workspace);
        $document = Fixtures::document($workspace, $owner, 'Role matrix');
        $grants = [];

        if ($role === AccessRole::ADMIN->value) {
            $member->setRole(PlatformRole::ADMIN);
        } elseif ($role !== AccessRole::OWNER->value) {
            $grants[] = $this->grant(
                $workspace,
                ResourceType::LIBRARY_ITEM,
                $document,
                PrincipalType::USER,
                $member,
                AccessRole::from($role),
                $owner,
            );
        } else {
            $member = $owner;
        }

        $decision = $this->service($grants)->decide($member, $document);
        self::assertSame(strtoupper($role), strtoupper((string) $decision->role?->value));
        foreach (AccessCapability::cases() as $capability) {
            self::assertSame(
                in_array($capability->value, $allowed, true),
                $decision->grants($capability),
                $role . ' / ' . $capability->value,
            );
        }
    }

    public function testPrivateRestrictedWorkspaceAndHighestRoleWins(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = $this->member('scopes@example.test', $workspace);
        $other = $this->member('other@example.test', $workspace);
        $document = Fixtures::document($workspace, $owner, 'Scoped');

        $service = $this->service([]);
        self::assertSame(AccessScope::PRIVATE, $service->decide($member, $document)->scope);
        self::assertNull($service->decide($member, $document)->role);

        $restricted = $this->service([
            $this->grant($workspace, ResourceType::LIBRARY_ITEM, $document, PrincipalType::USER, $member, AccessRole::VIEWER, $owner),
        ]);
        self::assertSame(AccessScope::RESTRICTED, $restricted->decide($other, $document)->scope);
        self::assertSame(AccessRole::VIEWER, $restricted->decide($member, $document)->role);

        $workspaceAccess = $this->service([
            $this->grant($workspace, ResourceType::LIBRARY_ITEM, $document, PrincipalType::WORKSPACE, $workspace, AccessRole::EDITOR, $owner),
            $this->grant($workspace, ResourceType::LIBRARY_ITEM, $document, PrincipalType::USER, $member, AccessRole::MANAGER, $owner),
        ]);
        $decision = $workspaceAccess->decide($member, $document);
        self::assertSame(AccessScope::WORKSPACE, $decision->scope);
        self::assertSame(AccessRole::EDITOR, $decision->workspaceRole);
        self::assertSame(AccessRole::MANAGER, $decision->role);
    }

    public function testAReaderOnlyReadsWhatIsSharedButKeepsWhatTheyCreated(): void
    {
        // Trou n°5 : le rôle limite ce qu'on reçoit par partage, pas ce qu'on a créé.
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $reader = $this->member('reader@example.test', $workspace);
        $shared = Fixtures::document($workspace, $owner, 'Shared');
        $own = Fixtures::document($workspace, $reader, 'Own');
        $memberships = $this->createMock(\Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface::class);
        $memberships->method('findForWorkspaceAndUser')->willReturn(new \Workspace\Domain\Entities\WorkspaceMembershipEntity(
            $workspace, $reader, \Workspace\Domain\ValueObjects\WorkspaceMembershipRole::VIEWER,
        ));
        $service = $this->service([
            $this->grant($workspace, ResourceType::LIBRARY_ITEM, $shared, PrincipalType::USER, $reader, AccessRole::MANAGER, $owner),
        ], $memberships);

        self::assertSame(AccessRole::VIEWER, $service->decide($reader, $shared)->role);
        self::assertSame(AccessRole::OWNER, $service->decide($reader, $own)->role);
    }

    public function testRecursiveFolderInheritanceAndWorkspaceOwnerManagerRole(): void
    {
        [$workspaceOwner, $workspace] = Fixtures::userAndWorkspace();
        $resourceOwner = $this->member('resource-owner@example.test', $workspace);
        $colleague = $this->member('inheritance@example.test', $workspace);
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Hidden client', $resourceOwner);
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Shared project', $resourceOwner))
            ->setParent($client);
        $document = Fixtures::document($workspace, $resourceOwner, 'Inherited document')
            ->setWorkFolder($project);
        $grants = [
            $this->grant($workspace, ResourceType::WORK_FOLDER, $client, PrincipalType::WORKSPACE, $workspace, AccessRole::EDITOR, $resourceOwner),
        ];
        $service = $this->service($grants);

        $memberDecision = $service->decide($colleague, $document);
        self::assertSame(AccessRole::EDITOR, $memberDecision->role);
        self::assertCount(1, $memberDecision->inheritedFrom);
        self::assertSame('Hidden client', $memberDecision->inheritedFrom[0]['name']);
        self::assertTrue($memberDecision->grants(AccessCapability::CREATE_CHILD));

        $ownerDecision = $service->decide($workspaceOwner, $document);
        self::assertSame(AccessRole::MANAGER, $ownerDecision->role);
        self::assertTrue($ownerDecision->grants(AccessCapability::SHARE));
        self::assertFalse($ownerDecision->grants(AccessCapability::RESTORE));
    }

    public function testWorkspaceOwnerHasNoImplicitAccessToPrivateResource(): void
    {
        [$workspaceOwner, $workspace] = Fixtures::userAndWorkspace();
        $resourceOwner = $this->member('private-owner@example.test', $workspace);
        $document = Fixtures::document($workspace, $resourceOwner, 'Private');

        self::assertNull($this->service([])->decide($workspaceOwner, $document)->role);
    }

    public function testTrashedFolderMasksItsDescendantsUntilRestored(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Trashed project', $owner);
        $document = Fixtures::document($workspace, $owner, 'Hidden descendant')->setWorkFolder($folder);
        $service = $this->service([]);

        $folder->trash($owner);
        self::assertSame(AccessRole::OWNER, $service->decide($owner, $folder)->role);
        self::assertNull($service->decide($owner, $document)->role);
        self::assertFalse($service->isGranted(AccessCapability::READ, $owner, $document));

        $folder->restore();
        self::assertSame(AccessRole::OWNER, $service->decide($owner, $document)->role);
    }

    public function testPublicPublicationDoesNotCreateInternalRole(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = $this->member('public@example.test', $workspace);
        $document = Fixtures::document($workspace, $owner, 'Published');
        $document->setVisibility(Visibility::PUBLIC);

        $decision = $this->service([])->decide($member, $document);
        self::assertSame(PublicationState::PUBLIC, $decision->publication);
        self::assertNull($decision->role);
        self::assertFalse($decision->grants(AccessCapability::READ));
    }

    public function testCommenterFallsBackToViewerAndCanvasExecutionRequiresEditor(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = $this->member('fallback@example.test', $workspace);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'No comments', $owner);
        $canvas = new VisualStudioProjectEntity($workspace, $owner, 'Canvas');
        $service = $this->service([
            $this->grant($workspace, ResourceType::WORK_FOLDER, $folder, PrincipalType::USER, $member, AccessRole::COMMENTER, $owner),
            $this->grant($workspace, ResourceType::VISUAL_STUDIO_PROJECT, $canvas, PrincipalType::USER, $member, AccessRole::VIEWER, $owner),
        ]);

        self::assertSame(AccessRole::VIEWER, $service->decide($member, $folder)->role);
        self::assertFalse($service->isGranted(AccessCapability::COMMENT, $member, $folder));
        self::assertTrue($service->isGranted(AccessCapability::READ, $member, $canvas));
        self::assertFalse($service->isGranted(AccessCapability::USE, $member, $canvas));
    }

    public function testAdministratorOutsideWorkspaceReceivesAuditableAdminRole(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $admin = $this->member('admin@example.test');
        $admin->setRole(PlatformRole::ADMIN);
        $document = Fixtures::document($workspace, $owner, 'Private admin access');

        $decision = $this->service([])->decide($admin, $document);
        self::assertSame(AccessRole::ADMIN, $decision->role);
        foreach (AccessCapability::cases() as $capability) {
            self::assertTrue($decision->grants($capability), $capability->value);
        }
    }

    public static function roleCapabilityProvider(): iterable
    {
        $viewer = ['discover', 'read', 'download', 'use'];
        $commenter = [...$viewer, 'comment'];
        $editor = [...$commenter, 'edit', 'create_child'];
        $manager = [...$editor, 'move', 'share', 'publish', 'trash'];
        $owner = [...$manager, 'restore', 'purge', 'transfer'];

        yield AccessRole::VIEWER->value => [AccessRole::VIEWER->value, $viewer];
        yield AccessRole::COMMENTER->value => [AccessRole::COMMENTER->value, $commenter];
        yield AccessRole::EDITOR->value => [AccessRole::EDITOR->value, $editor];
        yield AccessRole::MANAGER->value => [AccessRole::MANAGER->value, $manager];
        yield AccessRole::OWNER->value => [AccessRole::OWNER->value, $owner];
        yield AccessRole::ADMIN->value => [AccessRole::ADMIN->value, $owner];
    }

    /** @param list<ResourceAccessGrantEntity> $grants */
    private function service(array $grants, ?\Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface $memberships = null): AccessDecisionService
    {
        $repository = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $repository->method('ofResource')->willReturnCallback(
            static function (ResourceType $type, \Shared\Domain\ValueObjects\Id $id) use ($grants): array {
                return array_values(array_filter(
                    $grants,
                    static fn (ResourceAccessGrantEntity $grant): bool => $grant->getResourceType()->canonical() === $type->canonical()
                        && $grant->getResourceId()->equals($id),
                ));
            },
        );

        return new AccessDecisionService($repository, new AccessResourceDescriptorFactory(), memberships: $memberships);
    }

    private function grant(
        WorkspaceEntity $workspace,
        ResourceType $type,
        object $resource,
        PrincipalType $principalType,
        object $principal,
        AccessRole $role,
        UserEntity $actor,
    ): ResourceAccessGrantEntity {
        return new ResourceAccessGrantEntity(
            $workspace,
            $type,
            $resource->getId(),
            $principalType,
            $principal->getId(),
            $role,
            $actor,
        );
    }

    private function member(string $email, ?WorkspaceEntity $workspace = null): UserEntity
    {
        $user = new UserEntity(
            new Email($email),
            new FirstName('Access'),
            new LastName('Tester'),
        );
        if ($workspace !== null) {
            $workspace->addUser($user);
            $user->setCurrentWorkspace($workspace);
        }

        return $user;
    }
}
