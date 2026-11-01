<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\ValueObjects\ComposioConnectionState;
use DomainException;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ComposioConnectionEntityTest extends TestCase
{
    public function testANewConnectionIsPendingAndNotYetUsable(): void
    {
        $connection = $this->connection('gmail');

        $this->assertSame(ComposioConnectionState::PENDING, $connection->getState());
        $this->assertNull($connection->getConnectedAccountId());
        $this->assertFalse($connection->isUsable());
    }

    public function testItBecomesUsableOnlyOnceComposioReturnsAnAccount(): void
    {
        $connection = $this->connection('gmail');
        $connection->activate('ca_7f3d9b21');

        $this->assertSame(ComposioConnectionState::ACTIVE, $connection->getState());
        $this->assertSame('ca_7f3d9b21', $connection->getConnectedAccountId());
        $this->assertTrue($connection->isUsable());
    }

    public function testAFailedConnectionExposesNoTool(): void
    {
        $connection = $this->connection('github');
        $connection->fail();

        $this->assertFalse($connection->isUsable());
    }

    public function testARevokedConnectionCannotBeSilentlyReactivated(): void
    {
        $connection = $this->connection('slack');
        $connection->activate('ca_1');
        $connection->revoke();

        $this->assertFalse($connection->isUsable());

        $this->expectException(DomainException::class);
        $connection->activate('ca_2');
    }

    public function testAnActivationWithoutAnAccountIdIsRefused(): void
    {
        $connection = $this->connection('notion');

        $this->expectException(DomainException::class);
        $connection->activate('   ');
    }

    /**
     * The connection belongs to the person: letting a non-member hold one
     * would be the workspace-wide connection we deliberately did not build.
     */
    public function testANonMemberCannotHoldAConnection(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasUser')->willReturn(false);

        $this->expectException(DomainException::class);
        new ComposioConnectionEntity(
            $workspace,
            $this->createMock(UserEntity::class),
            'gmail',
        );
    }

    public function testToolkitSlugsAreNormalizedAndValidated(): void
    {
        $this->assertSame('gmail', $this->connection(' GMail ')->getToolkit());

        $this->expectException(DomainException::class);
        $this->connection('gmail; drop table');
    }

    private function connection(string $toolkit): ComposioConnectionEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasUser')->willReturn(true);

        return new ComposioConnectionEntity(
            $workspace,
            $this->createMock(UserEntity::class),
            $toolkit,
        );
    }
}
