<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Fixtures;
use User\Application\CommandHandlers\DeleteAccountCommandHandler;
use User\Application\Commands\DeleteAccountCommand;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Application\Privacy\PrivacyErasureReceipt;
use User\Application\Privacy\PrivacyErasureStatus;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AccountDeletionBlockedException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class DeleteAccountCommandHandlerTest extends TestCase
{
    public function testOwnerWithWorkspaceMembersCannotDeleteAccount(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $workspace->addUser(new UserEntity(
            new Email('member@example.test'),
            new FirstName('Workspace'),
            new LastName('Member')
        ));

        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::never())->method('eraseImmediately');

        $this->expectException(AccountDeletionBlockedException::class);
        (new DeleteAccountCommandHandler($orchestrator))->handle(
            new DeleteAccountCommand(
                $owner,
                null,
                'DELETE',
                $owner->getEmail()->value
            )
        );
    }

    public function testSingleUserAccountIsErasedImmediately(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $receipt = new PrivacyErasureReceipt(
            '05dc6ce3-0eb5-4f65-aa78-876e80fe1f90',
            'subject-reference',
            PrivacyErasureStatus::BLOCKED,
            [],
            null,
            null
        );
        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::once())
            ->method('eraseImmediately')
            ->with($user)
            ->willReturn($receipt);

        $actual = (new DeleteAccountCommandHandler($orchestrator))->handle(
            new DeleteAccountCommand(
                $user,
                null,
                'DELETE',
                strtoupper($user->getEmail()->value)
            )
        );

        self::assertSame($receipt, $actual);
    }

    public function testExplicitConfirmationIsRequired(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::never())->method('eraseImmediately');

        $this->expectException(AccountDeletionBlockedException::class);
        (new DeleteAccountCommandHandler($orchestrator))->handle(
            new DeleteAccountCommand(
                $user,
                null,
                'yes',
                $user->getEmail()->value
            )
        );
    }

    public function testPasswordlessAccountMustConfirmItsEmail(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::never())->method('eraseImmediately');

        $this->expectException(AccountDeletionBlockedException::class);
        (new DeleteAccountCommandHandler($orchestrator))->handle(
            new DeleteAccountCommand(
                $user,
                null,
                'DELETE',
                'different@example.test'
            )
        );
    }

    public function testMicrosoftManagedAccountRequiresEnterpriseRemoval(): void
    {
        $user = UserEntity::microsoftManaged(
            new FirstName('Managed'),
            new LastName('User'),
            new Email('managed@example.test'),
        );
        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::never())->method('eraseImmediately');

        $this->expectException(AccountDeletionBlockedException::class);
        (new DeleteAccountCommandHandler($orchestrator))->handle(
            new DeleteAccountCommand(
                $user,
                null,
                'DELETE',
                'managed@example.test',
            )
        );
    }

    public function testHttpEndpointDefaultsToDisabled(): void
    {
        $method = new ReflectionMethod(
            \Presentation\RequestHandlers\Api\Account\DeleteAccountRequestHandler::class,
            '__construct'
        );
        $parameter = $method->getParameters()[2];

        self::assertTrue($parameter->isDefaultValueAvailable());
        self::assertFalse($parameter->getDefaultValue());
    }
}
