<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Application\Services\AiContextAccessService;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AiContextAccessServiceTest extends TestCase
{
    public function testConversationPolicyEnforcesOwnershipSharingAndActiveWorkspace(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = $this->member('context-colleague@example.test', $workspace);
        $outsider = $this->user('context-outsider@example.test');
        $admin = $this->user('context-admin@example.test')->setRole(Role::ADMIN);
        $conversation = Fixtures::conversation($workspace, $owner);
        $service = new AiContextAccessService(new LibraryItemReadPolicy());

        self::assertTrue($service->canReadConversation($owner, $workspace, $conversation));
        self::assertFalse($service->canReadConversation($colleague, $workspace, $conversation));
        self::assertFalse($service->canReadConversation($outsider, $workspace, $conversation));
        self::assertFalse($service->canReadConversation($admin, $workspace, $conversation));
        self::assertFalse($service->canReadConversation(
            $admin,
            $admin->getCurrentWorkspace(),
            $conversation,
        ));
        $workspace->addUser($admin);
        $admin->setCurrentWorkspace($workspace);
        self::assertTrue($service->canReadConversation($admin, $workspace, $conversation));

        $conversation->setVisibility(Visibility::WORKSPACE);
        self::assertTrue($service->canReadConversation($colleague, $workspace, $conversation));
        self::assertFalse($service->canReadConversation($outsider, $workspace, $conversation));
    }

    public function testWorkFolderEnforcementUsesViewerGrantAndFailsClosed(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $viewer = $this->member('context-viewer@example.test', $workspace);
        $admin = $this->user('context-folder-admin@example.test')->setRole(Role::ADMIN);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Restricted project',
            $owner,
        );
        $grant = new ResourceAccessGrantEntity(
            $workspace,
            ResourceType::WORK_FOLDER,
            $folder->getId(),
            PrincipalType::USER,
            $viewer->getId(),
            AccessRole::VIEWER,
            $owner,
        );
        $access = $this->access([$grant]);
        $previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';

        try {
            self::assertTrue((new AiContextAccessService(
                new LibraryItemReadPolicy(),
                $access,
            ))->canReadWorkFolder($viewer, $workspace, $folder));
            self::assertFalse((new AiContextAccessService(
                new LibraryItemReadPolicy(),
            ))->canReadWorkFolder($viewer, $workspace, $folder));
            self::assertFalse((new AiContextAccessService(
                new LibraryItemReadPolicy(),
                $access,
            ))->canReadWorkFolder(
                $viewer,
                $viewer->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Other')),
                $folder,
            ));
            self::assertFalse((new AiContextAccessService(
                new LibraryItemReadPolicy(),
                $access,
            ))->canReadWorkFolder($admin, $workspace, $folder));
            $workspace->addUser($admin);
            $admin->setCurrentWorkspace($workspace);
            self::assertTrue((new AiContextAccessService(
                new LibraryItemReadPolicy(),
                $access,
            ))->canReadWorkFolder($admin, $workspace, $folder));
        } finally {
            $this->restorePolicyMode($previousMode);
        }
    }

    public function testShadowModePreservesWorkspaceMembershipFallback(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = $this->member('context-shadow@example.test', $workspace);
        $outsider = $this->user('context-shadow-outsider@example.test');
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Legacy project',
            $owner,
        );
        $previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'shadow';

        try {
            $service = new AiContextAccessService(new LibraryItemReadPolicy());
            self::assertTrue($service->canReadWorkFolder($member, $workspace, $folder));
            self::assertFalse($service->canReadWorkFolder($outsider, $workspace, $folder));
            self::assertFalse((new AiContextAccessService(
                new LibraryItemReadPolicy(),
                $this->access([]),
            ))->canReadWorkFolder($member, $workspace, $folder));
        } finally {
            $this->restorePolicyMode($previousMode);
        }
    }

    /** @param list<ResourceAccessGrantEntity> $grants */
    private function access(array $grants): AccessDecisionService
    {
        $repository = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $repository->method('ofResource')->willReturnCallback(
            static function (ResourceType $type, \Shared\Domain\ValueObjects\Id $id) use ($grants): array {
                return array_values(array_filter(
                    $grants,
                    static fn(ResourceAccessGrantEntity $grant): bool
                        => $grant->getResourceType()->canonical() === $type->canonical()
                        && $grant->getResourceId()->equals($id),
                ));
            },
        );

        return new AccessDecisionService(
            $repository,
            new AccessResourceDescriptorFactory(),
        );
    }

    private function member(string $email, WorkspaceEntity $workspace): UserEntity
    {
        $user = $this->user($email);
        $workspace->addUser($user);
        $user->setCurrentWorkspace($workspace);

        return $user;
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Context'),
            new LastName('Tester'),
        );
    }

    private function restorePolicyMode(mixed $previousMode): void
    {
        if ($previousMode === null) {
            unset($_ENV['ACCESS_POLICY_MODE']);
            return;
        }

        $_ENV['ACCESS_POLICY_MODE'] = $previousMode;
    }
}
