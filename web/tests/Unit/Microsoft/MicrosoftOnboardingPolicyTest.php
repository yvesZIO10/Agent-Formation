<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Onboarding\MicrosoftAdminConsentEvidence;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\EnterpriseOnboardingChannel;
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
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftOnboardingPolicyTest extends TestCase
{
    public function testAssistedAndSelfServiceChannelsUseIdenticalControls(): void
    {
        [$owner, $workspace, $tenant, $claims, $consent] = $this->fixture();
        $policy = new OnboardingPolicy($this->emptyMemberships());

        foreach (EnterpriseOnboardingChannel::cases() as $channel) {
            $draft = new EnterpriseOnboardingDraftEntity(
                $workspace,
                $owner,
                $tenant,
                $channel,
                new DateTimeImmutable('+1 hour'),
            );
            $draft->invite();
            $policy->assertOperator($workspace, $owner);
            $policy->assertCompletion($draft, $consent, $claims);
            self::assertSame($channel, $draft->getChannel());
        }
    }

    public function testTenantCallbackParameterCannotReplaceExactTenantProof(): void
    {
        [$owner, $workspace, $tenant, , $consent] = $this->fixture();
        $draft = new EnterpriseOnboardingDraftEntity(
            $workspace,
            $owner,
            $tenant,
            EnterpriseOnboardingChannel::ASSISTED,
            new DateTimeImmutable('+1 hour'),
        );
        $wrongTenant = new MicrosoftTenantId(
            '22222222-2222-4222-8222-222222222222',
        );
        $wrongClaims = new MicrosoftOidcClaims(
            $wrongTenant,
            new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            ['Avatawork.TenantAdmin'],
            [],
            null,
            null,
            null,
            new DateTimeImmutable(),
        );

        $this->expectException(DomainException::class);
        (new OnboardingPolicy($this->emptyMemberships()))->assertCompletion(
            $draft,
            $consent,
            $wrongClaims,
        );
    }

    public function testMissingTenantAdminRoleIsRejected(): void
    {
        [$owner, $workspace, $tenant, , $consent] = $this->fixture();
        $draft = new EnterpriseOnboardingDraftEntity(
            $workspace,
            $owner,
            $tenant,
            EnterpriseOnboardingChannel::ASSISTED,
            new DateTimeImmutable('+1 hour'),
        );
        $claims = new MicrosoftOidcClaims(
            $tenant,
            new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            ['Avatawork.User'],
            [],
            null,
            null,
            null,
            new DateTimeImmutable(),
        );

        $this->expectException(DomainException::class);
        (new OnboardingPolicy($this->emptyMemberships()))->assertCompletion(
            $draft,
            $consent,
            $claims,
        );
    }

    public function testEntraIssuanceSkewDoesNotRejectFreshPromptedAuthentication(): void
    {
        [$owner, $workspace, $tenant, , $consent] = $this->fixture();
        $draft = new EnterpriseOnboardingDraftEntity(
            $workspace,
            $owner,
            $tenant,
            EnterpriseOnboardingChannel::ASSISTED,
            new DateTimeImmutable('+1 hour'),
        );
        $claims = new MicrosoftOidcClaims(
            $tenant,
            new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            ['Avatawork.TenantAdmin'],
            [],
            null,
            null,
            null,
            new DateTimeImmutable('-9 minutes'),
        );

        (new OnboardingPolicy($this->emptyMemberships()))->assertCompletion(
            $draft,
            $consent,
            $claims,
        );

        self::assertTrue(true);
    }

    public function testAuthenticationBeyondMaxAgeAndClockSkewIsRejected(): void
    {
        [$owner, $workspace, $tenant, , $consent] = $this->fixture();
        $draft = new EnterpriseOnboardingDraftEntity(
            $workspace,
            $owner,
            $tenant,
            EnterpriseOnboardingChannel::ASSISTED,
            new DateTimeImmutable('+1 hour'),
        );
        $claims = new MicrosoftOidcClaims(
            $tenant,
            new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            ['Avatawork.TenantAdmin'],
            [],
            null,
            null,
            null,
            new DateTimeImmutable('-11 minutes'),
        );

        $this->expectException(DomainException::class);
        (new OnboardingPolicy($this->emptyMemberships()))->assertCompletion(
            $draft,
            $consent,
            $claims,
        );
    }

    /** @return array{UserEntity,WorkspaceEntity,MicrosoftTenantId,MicrosoftOidcClaims,MicrosoftAdminConsentEvidence} */
    private function fixture(): array
    {
        $owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User'),
        );
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $tenant = new MicrosoftTenantId(
            '11111111-1111-4111-8111-111111111111',
        );
        $claims = new MicrosoftOidcClaims(
            $tenant,
            new MicrosoftObjectId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            ['Avatawork.TenantAdmin'],
            [],
            null,
            null,
            null,
            new DateTimeImmutable(),
        );
        $consent = MicrosoftAdminConsentEvidence::fromConsumedCallback(
            $tenant,
            'correlation-12345678',
            true,
            true,
        );

        return [$owner, $workspace, $tenant, $claims, $consent];
    }

    private function emptyMemberships(): WorkspaceMembershipRepositoryInterface
    {
        return new class implements WorkspaceMembershipRepositoryInterface {
            public function add(WorkspaceMembershipEntity $membership): void
            {
            }

            public function findForWorkspaceAndUser(
                Id $workspaceId,
                Id $userId,
            ): ?WorkspaceMembershipEntity {
                return null;
            }

            public function findMicrosoftMembership(
                WorkspaceEntity $workspace,
                UserEntity $user,
                MicrosoftTenantConnectionEntity $connection,
            ): ?WorkspaceMembershipEntity {
                return null;
            }
        };
    }
}
