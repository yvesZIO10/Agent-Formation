<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\AdminOverrideAuditService;
use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role as PlatformRole;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The override journal answers one question: did the platform privilege let
 * this admin reach something their own standing would have refused?
 *
 * Production logged 941 entries in five days because it recorded every
 * decision an admin took part in — one per serialized row of every list — and
 * the genuine bypasses were indistinguishable inside that volume.
 */
final class AdminOverrideAuditTest extends TestCase
{
    /** @var list<array<string,mixed>> */
    private array $recorded = [];

    public function testAnAdminReadingTheirOwnResourceIsNotAnOverride(): void
    {
        [$admin, $workspace] = Fixtures::userAndWorkspace();
        $admin->setRole(PlatformRole::ADMIN);
        $document = Fixtures::document($workspace, $admin, 'Owned by the admin');

        $decision = $this->service([])->decide(
            $admin,
            $document,
            null,
            AccessCapability::READ,
        );

        // The admin still resolves as ADMIN — only the journalling changed.
        self::assertSame(AccessRole::ADMIN, $decision->role);
        self::assertSame([], $this->recorded);
    }

    public function testAnAdminReadingSomeoneElsesPrivateResourceIsAnOverride(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $admin = $this->member('override-admin@example.test', $workspace);
        $admin->setRole(PlatformRole::ADMIN);
        $document = Fixtures::document($workspace, $owner, 'Owned by someone else');

        $this->service([])->decide($admin, $document, null, AccessCapability::READ);

        self::assertCount(1, $this->recorded);
        self::assertSame('read', $this->recorded[0]['capability']);
        self::assertSame((string) $document->getId(), $this->recorded[0]['resource_id']);
    }

    public function testAGrantThatAlreadyAllowsTheCapabilityIsNotAnOverride(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $admin = $this->member('granted-admin@example.test', $workspace);
        $admin->setRole(PlatformRole::ADMIN);
        $document = Fixtures::document($workspace, $owner, 'Explicitly shared');

        $grant = $this->grant($workspace, $document, $admin, AccessRole::EDITOR, $owner);

        $this->service([$grant])->decide($admin, $document, null, AccessCapability::READ);

        self::assertSame([], $this->recorded);
    }

    public function testAGrantTooWeakForTheCapabilityIsStillAnOverride(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $admin = $this->member('weak-grant-admin@example.test', $workspace);
        $admin->setRole(PlatformRole::ADMIN);
        $document = Fixtures::document($workspace, $owner, 'Read-only share');

        // VIEWER covers READ but not EDIT; asking to edit is a real bypass.
        $grant = $this->grant($workspace, $document, $admin, AccessRole::VIEWER, $owner);
        $service = $this->service([$grant]);

        $service->decide($admin, $document, null, AccessCapability::READ);
        self::assertSame([], $this->recorded);

        $service->decide($admin, $document, null, AccessCapability::EDIT);
        self::assertCount(1, $this->recorded);
        self::assertSame('edit', $this->recorded[0]['capability']);
    }

    public function testANonAdminNeverReachesTheOverrideJournal(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $stranger = $this->member('stranger@example.test', $workspace);
        $document = Fixtures::document($workspace, $owner, 'Not theirs');

        $decision = $this->service([])->decide(
            $stranger,
            $document,
            null,
            AccessCapability::READ,
        );

        self::assertNull($decision->role);
        self::assertSame([], $this->recorded);
    }

    public function testListSerializationOfOwnedItemsStaysSilent(): void
    {
        // The shape that produced the volume: one decide() per row.
        [$admin, $workspace] = Fixtures::userAndWorkspace();
        $admin->setRole(PlatformRole::ADMIN);
        $service = $this->service([]);

        for ($i = 0; $i < 40; $i++) {
            $service->decide(
                $admin,
                Fixtures::document($workspace, $admin, 'Row ' . $i),
                null,
                AccessCapability::READ,
            );
        }

        self::assertSame([], $this->recorded);
    }

    /** @param list<ResourceAccessGrantEntity> $grants */
    private function service(array $grants): AccessDecisionService
    {
        $repository = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $repository->method('ofResource')->willReturnCallback(
            static function (ResourceType $type, Id $id) use ($grants): array {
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
            new AdminOverrideAuditService(
                // The trail is unmockable and irrelevant here: recordBestEffort
                // swallows its own failures, so the metric line still fires and
                // is what the journal is read through.
                new SecurityAuditTrail($this->createMock(Connection::class), 'test', [], 1),
                $this->collectingLogger(),
            ),
        );
    }

    private function collectingLogger(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            function (string $message, array $context = []): void {
                if ($message === 'access_admin_override_total') {
                    $this->recorded[] = $context;
                }
            },
        );

        return $logger;
    }

    private function member(string $email, WorkspaceEntity $workspace): UserEntity
    {
        $user = new UserEntity(
            new Email($email),
            new FirstName('Access'),
            new LastName('Member'),
        );
        $workspace->addUser($user);

        return $user;
    }

    private function grant(
        WorkspaceEntity $workspace,
        object $resource,
        UserEntity $principal,
        AccessRole $role,
        UserEntity $actor,
    ): ResourceAccessGrantEntity {
        return new ResourceAccessGrantEntity(
            $workspace,
            ResourceType::LIBRARY_ITEM,
            $resource->getId(),
            PrincipalType::USER,
            $principal->getId(),
            $role,
            $actor,
        );
    }
}
