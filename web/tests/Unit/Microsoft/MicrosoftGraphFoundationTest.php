<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DomainException;
use InvalidArgumentException;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\GraphScopeSet;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftGraphFoundationTest extends TestCase
{
    public function testApplicationsMustBePairwiseDistinct(): void
    {
        $connection = $this->connection();
        $same = new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

        $this->expectException(DomainException::class);
        $connection->configureGraphApplications(
            $same,
            $same,
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
        );
    }

    public function testLeastPrivilegeScopeProfilesRejectGlobalPermissions(): void
    {
        self::assertTrue(GraphScopeSet::delegated()->contains(GraphScopeSet::SITES_SELECTED));
        self::assertSame('https://graph.microsoft.com/.default', GraphScopeSet::service()->asOAuthValue());

        $this->expectException(InvalidArgumentException::class);
        new GraphScopeSet(
            ['Sites.Selected', 'Sites.ReadWrite.All', 'offline_access', 'openid', 'profile'],
            GraphAccessMode::DELEGATED,
        );
    }

    public function testServiceSelectedGrantCannotEverBeWritable(): void
    {
        $connection = $this->connection();
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );

        $this->expectException(DomainException::class);
        new MicrosoftSelectedGrantEntity(
            $connection->getWorkspace(),
            $connection,
            $connection->getServiceClientId() ?? throw new \LogicException(),
            'tenant.sharepoint.com,site-id,web-id',
            GraphAccessMode::SERVICE,
            SelectedGrantRole::WRITE,
        );
    }

    private function connection(): MicrosoftTenantConnectionEntity
    {
        $owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User'),
        );
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity(
            $workspace,
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $connection->activate();
        return $connection;
    }
}
