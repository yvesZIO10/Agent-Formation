<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\Services\VoiceUsagePolicy;
use Voice\Domain\ValueObjects\ExternalId;
use Voice\Domain\ValueObjects\Name;
use Voice\Domain\ValueObjects\Provider;
use Voice\Domain\ValueObjects\SampleUrl;
use Workspace\Domain\Entities\WorkspaceEntity;

final class VoiceUsagePolicyTest extends TestCase
{
    public function testPublicVoiceCanBeUsedAcrossWorkspaces(): void
    {
        [$owner, $workspace] = $this->userAndWorkspace('owner@example.test');
        [$other, $otherWorkspace] = $this->userAndWorkspace('other@example.test');
        $voice = $this->voice($workspace, $owner, Visibility::PUBLIC);

        self::assertTrue($this->policy()->isGranted($other, $voice, $otherWorkspace));
    }

    public function testPrivateVoiceIsLimitedToItsOwnerAndWorkspace(): void
    {
        [$owner, $workspace] = $this->userAndWorkspace('owner@example.test');
        [$other, $otherWorkspace] = $this->userAndWorkspace('other@example.test');
        $voice = $this->voice($workspace, $owner, Visibility::PRIVATE);

        self::assertTrue($this->policy()->isGranted($owner, $voice, $workspace));
        self::assertFalse($this->policy()->isGranted($other, $voice, $workspace));
        self::assertFalse($this->policy()->isGranted($owner, $voice, $otherWorkspace));
    }

    public function testWorkspaceVoiceRequiresMembershipInTheSameWorkspace(): void
    {
        [$owner, $workspace] = $this->userAndWorkspace('owner@example.test');
        [$member, $memberWorkspace] = $this->userAndWorkspace('member@example.test');
        [$outsider] = $this->userAndWorkspace('outsider@example.test');
        $workspace->addUser($member);
        $voice = $this->voice($workspace, $owner, Visibility::WORKSPACE);

        self::assertTrue($this->policy()->isGranted($owner, $voice, $workspace));
        self::assertTrue($this->policy()->isGranted($member, $voice, $workspace));
        self::assertFalse($this->policy()->isGranted($outsider, $voice, $workspace));
        self::assertFalse($this->policy()->isGranted($member, $voice, $memberWorkspace));
    }

    public function testNonPublicVoiceWithoutAnOwnerWorkspaceFailsClosed(): void
    {
        [$user, $workspace] = $this->userAndWorkspace('user@example.test');
        $voice = new VoiceEntity(
            new Provider('test'),
            new Model('test-voice'),
            new Name('Test voice'),
            new ExternalId('voice-1'),
            new SampleUrl(),
        );
        $voice->setVisibility(Visibility::PRIVATE);

        self::assertFalse($this->policy()->isGranted($user, $voice, $workspace));
    }

    private function voice(
        WorkspaceEntity $workspace,
        UserEntity $owner,
        Visibility $visibility,
    ): VoiceEntity {
        $voice = new VoiceEntity(
            new Provider('test'),
            new Model('test-voice'),
            new Name('Test voice'),
            new ExternalId('voice-1'),
            new SampleUrl(),
        );
        $voice->setOwner($workspace, $owner);
        $voice->setVisibility($visibility);

        return $voice;
    }

    /** @return array{UserEntity, WorkspaceEntity} */
    private function userAndWorkspace(string $email): array
    {
        $user = new UserEntity(
            new Email($email),
            new FirstName('Test'),
            new LastName('User')
        );

        return [$user, $user->getCurrentWorkspace()];
    }

    private function policy(): VoiceUsagePolicy
    {
        return new VoiceUsagePolicy();
    }
}
