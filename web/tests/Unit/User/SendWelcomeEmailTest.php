<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;
use User\Domain\Events\EmailVerifiedEvent;
use User\Domain\Events\UserCreatedEvent;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\Listeners\SendWelcomeEmail;

final class SendWelcomeEmailTest extends TestCase
{
    /**
     * @dataProvider policies
     */
    public function testTheWelcomeEmailLeavesOnce(?string $policy, int $atSignup, int $onceConfirmed): void
    {
        $sent = 0;
        $listener = $this->listener($policy, $sent);
        $user = $this->user();

        $listener(new UserCreatedEvent($user));
        self::assertSame($atSignup, $sent);

        $user->verifyEmail($user->getEmailVerificationToken());
        $listener(new EmailVerifiedEvent($user));
        self::assertSame($onceConfirmed, $sent - $atSignup);
    }

    /** @return array<string,array{?string,int,int}> */
    public static function policies(): array
    {
        return [
            'not set yet' => [null, 1, 0],
            'never checked' => ['none', 1, 0],
            'relaxed' => ['relaxed', 1, 0],
            'strict' => ['strict', 0, 1],
        ];
    }

    /** Someone invited by e-mail: the link itself proves the address, before the account is announced. */
    public function testAnAddressConfirmedBeforeTheAccountIsWelcomedAtSignup(): void
    {
        foreach ([null, 'none', 'relaxed', 'strict'] as $policy) {
            $sent = 0;
            $user = $this->user();
            $user->verifyEmail($user->getEmailVerificationToken());
            $this->listener($policy, $sent)(new UserCreatedEvent($user));
            self::assertSame(1, $sent, (string) $policy);
        }
    }

    private function listener(?string $policy, int &$sent): SendWelcomeEmail
    {
        $service = $this->createMock(EmailService::class);
        $service->method('sendTemplate')->willReturnCallback(function () use (&$sent): void {
            $sent++;
        });

        return new SendWelcomeEmail($service, new CanonicalPublicUrl('demo.example.test', true), $policy);
    }

    private function user(): UserEntity
    {
        return new UserEntity(new Email('patron@example.test'), new FirstName('Essai'), new LastName('Pilote'));
    }
}
