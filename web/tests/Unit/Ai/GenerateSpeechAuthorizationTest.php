<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateSpeechCommandHandler;
use Ai\Application\Commands\GenerateSpeechCommand;
use Ai\Application\Services\Titler;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\Services\BillingService;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\Exceptions\VoiceNotAccessibleException;
use Voice\Domain\Services\VoiceUsagePolicy;
use Voice\Domain\ValueObjects\ExternalId;
use Voice\Domain\ValueObjects\Name;
use Voice\Domain\ValueObjects\Provider;
use Voice\Domain\ValueObjects\SampleUrl;
use Voice\Domain\VoiceRepositoyInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class GenerateSpeechAuthorizationTest extends TestCase
{
    public function testCommandLayerRejectsForeignPrivateVoiceBeforeBillingOrProviderCalls(): void
    {
        $owner = $this->user('owner@example.test');
        $attacker = $this->user('attacker@example.test');
        $voice = new VoiceEntity(
            new Provider('test'),
            new Model('test-voice'),
            new Name('Private voice'),
            new ExternalId('voice-1'),
            new SampleUrl(),
        );
        $voice->setOwner($owner->getCurrentWorkspace(), $owner);
        $voice->setVisibility(Visibility::PRIVATE);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('assertCanConsume');
        $billing->expects(self::never())->method('consume');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        $handler = new GenerateSpeechCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(VoiceRepositoyInterface::class),
            $this->createStub(LibraryItemRepositoryInterface::class),
            $cdn,
            $billing,
            new VoiceUsagePolicy(),
        );

        $this->expectException(VoiceNotAccessibleException::class);
        $handler->handle(new GenerateSpeechCommand(
            $attacker->getCurrentWorkspace(),
            $attacker,
            $voice
        ));
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Test'),
            new LastName('User')
        );
    }
}
