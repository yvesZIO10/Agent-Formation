<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\ContactEmailUnavailableException;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftManagedUserTest extends TestCase
{
    public function testManagedAccountHasNoInventedEmailPasswordOrPersonalWorkspace(): void
    {
        $user = UserEntity::microsoftManaged(new FirstName('Ada'), new LastName('Lovelace'));

        self::assertSame(AccountOrigin::MICROSOFT_MANAGED, $user->getAccountOrigin());
        self::assertNull($user->getEmail());
        self::assertFalse($user->hasVerifiedContactEmail());
        self::assertFalse($user->hasPassword());
        self::assertNull($user->getCurrentWorkspace());
        self::assertCount(0, iterator_to_array($user->getOwnedWorkspaces()));

        $this->expectException(ContactEmailUnavailableException::class);
        $user->requireContactEmail();
    }

    public function testLocalAccountKeepsPersonalWorkspaceAndEmail(): void
    {
        $user = new UserEntity(
            new Email('local@example.test'),
            new FirstName('Local'),
            new LastName('User'),
        );

        self::assertSame(AccountOrigin::LOCAL, $user->getAccountOrigin());
        self::assertNotNull($user->getCurrentWorkspace());
        self::assertSame('Personal', $user->getCurrentWorkspace()?->getName()->value);
    }

    public function testSameObjectIdInTwoTenantsCreatesDistinctIdentityKeys(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $oid = new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $firstUser = UserEntity::microsoftManaged(new FirstName('First'), new LastName('User'));
        $secondUser = UserEntity::microsoftManaged(new FirstName('Second'), new LastName('User'));
        $tenantA = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $tenantB = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('22222222-2222-4222-8222-222222222222'));

        $identityA = new MicrosoftWorkspaceIdentityEntity($workspace, $tenantA, $firstUser, $oid);
        $identityB = new MicrosoftWorkspaceIdentityEntity($workspace, $tenantB, $secondUser, $oid);

        self::assertTrue($identityA->getObjectId()->equals($identityB->getObjectId()));
        self::assertFalse($identityA->getTenantConnection()->getTenantId()->equals($identityB->getTenantConnection()->getTenantId()));
        self::assertFalse($identityA->getUser()->getId()->equals($identityB->getUser()->getId()));
    }
}
