<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use User\Application\Commands\BasicAuthCommand;
use User\Application\CommandHandlers\BasicAuthCommandHandler;
use User\Application\Services\PasswordVerificationDecoy;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/** Audit C2-19 : un compte sans mot de passe répondait plus vite, donc se repérait. */
final class PasswordlessAccountDecoyTest extends TestCase
{
    public function testAnAccountWithoutPasswordPaysTheDecoyComparisonAndIsRefused(): void
    {
        $sso = new UserEntity(new Email('sso@example.test'), new FirstName('Sso'), new LastName('Only'));
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('ofEmail')->willReturn($sso);
        $decoy = $this->createMock(PasswordVerificationDecoy::class);
        $decoy->expects(self::once())->method('verify')->with('guess');

        $this->expectException(InvalidPasswordException::class);
        (new BasicAuthCommandHandler($users, $decoy))->handle(new BasicAuthCommand('sso@example.test', 'guess'));
    }
}
