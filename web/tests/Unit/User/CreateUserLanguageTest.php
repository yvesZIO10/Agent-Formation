<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Affiliate\Domain\Repositories\AffiliateRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\I18n\LocaleSettings;
use User\Application\CommandHandlers\CreateUserCommandHandler;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Infrastructure\Services\EmailChecker;

/** An account created without a language (SSO, installer) speaks the platform language. */
final class CreateUserLanguageTest extends TestCase
{
    public function testAnAccountWithoutLanguageGetsThePlatformDefault(): void
    {
        $user = $this->handler()->handle(new CreateUserCommand('sso@example.test', 'Ada', 'Lovelace'));

        self::assertSame('fr-FR', $user->getLanguage()->value);
    }

    public function testAChosenLanguageIsKept(): void
    {
        $command = (new CreateUserCommand('signup@example.test', 'Ada', 'Lovelace'))->setLanguage('en-US');

        self::assertSame('en-US', $this->handler()->handle($command)->getLanguage()->value);
    }

    private function handler(): CreateUserCommandHandler
    {
        $checker = $this->createMock(EmailChecker::class);
        $checker->method('isValid')->willReturn(true);

        return new CreateUserCommandHandler(
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(AffiliateRepositoryInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $checker,
            new LocaleSettings(
                [['code' => 'en-US', 'enabled' => true], ['code' => 'fr-FR', 'enabled' => true]],
                'fr-FR',
            ),
        );
    }
}
