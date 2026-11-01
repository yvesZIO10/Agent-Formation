<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Application\CommandHandlers\DeleteUserCommandHandler;
use User\Application\Commands\DeleteUserCommand;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Application\Privacy\PrivacyErasureReceipt;
use User\Application\Privacy\PrivacyErasureStatus;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AccountDeletionBlockedException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

final class DeleteUserCommandHandlerTest extends TestCase
{
    public function testAdministrativeDeletionErasesImmediately(): void
    {
        [$subject] = Fixtures::userAndWorkspace();
        $actor = new UserEntity(
            new Email('admin@example.test'),
            new FirstName('Audit'),
            new LastName('Admin')
        );
        $actor->setRole(Role::ADMIN);
        $receipt = new PrivacyErasureReceipt(
            '05dc6ce3-0eb5-4f65-aa78-876e80fe1f90',
            'subject-reference',
            PrivacyErasureStatus::COMPLETED,
            [],
            null,
            null
        );

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->expects(self::once())
            ->method('ofUniqueKey')
            ->willReturn($subject);
        $users->expects(self::never())->method('remove');

        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::once())
            ->method('eraseImmediately')
            ->with($subject, $actor, 'admin')
            ->willReturn($receipt);

        $actual = (new DeleteUserCommandHandler(
            $users,
            $orchestrator,
        ))->handle(new DeleteUserCommand(
            (string) $subject->getId(),
            $actor,
        ));

        self::assertSame($receipt, $actual);
    }

    public function testAdministrativeDeletionCannotEraseAWorkspaceWithMembers(): void
    {
        [$subject, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(
            new Email('member@example.test'),
            new FirstName('Workspace'),
            new LastName('Member')
        );
        $workspace->addUser($member);

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofUniqueKey')->willReturn($subject);
        $orchestrator = $this->createMock(
            PrivacyErasureOrchestratorInterface::class
        );
        $orchestrator->expects(self::never())->method('eraseImmediately');

        $this->expectException(AccountDeletionBlockedException::class);

        (new DeleteUserCommandHandler($users, $orchestrator))->handle(
            new DeleteUserCommand((string) $subject->getId(), null)
        );
    }
}
