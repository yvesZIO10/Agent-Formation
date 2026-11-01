<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\Api\Workspaces\ReadWorkspaceRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class WorkspaceAccess41Test extends TestCase
{
    public function testWorkspaceReadRejectsNonMember(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $outsider = new UserEntity(
            new Email('outsider@example.test'),
            new FirstName('Outside'),
            new LastName('User')
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($workspace);
        $handler = new ReadWorkspaceRequestHandler($dispatcher);
        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $outsider)
            ->withAttribute('id', (string) $workspace->getId());

        try {
            $handler->handle($request);
            self::fail('Expected workspace membership validation to reject the request.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::NOT_FOUND, $exception->statusCode);
        }
    }

    public function testWorkspaceManagementHidesForeignWorkspace(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $outsider = new UserEntity(
            new Email('foreign@example.test'),
            new FirstName('Foreign'),
            new LastName('User')
        );
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($workspace);
        $control = new WorkspaceAccessControl($dispatcher);

        try {
            $control->denyUnlessGranted(
                Permission::WORKSPACE_MANAGE,
                $outsider,
                (string) $workspace->getId()
            );
            self::fail('Expected a foreign workspace to be hidden.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::NOT_FOUND, $exception->statusCode);
        }
    }

    public function testWorkspaceManagementReturnsForbiddenForMemberRole(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(
            new Email('member@example.test'),
            new FirstName('Workspace'),
            new LastName('Member')
        );
        $workspace->addUser($member);
        $dispatcher = $this->createMock(Dispatcher::class);
        $control = new WorkspaceAccessControl($dispatcher);

        try {
            $control->denyUnlessGranted(
                Permission::WORKSPACE_MANAGE,
                $member,
                $workspace
            );
            self::fail('Expected a non-owner member to be denied.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::FORBIDDEN, $exception->statusCode);
        }
    }

    public function testWorkspaceReadReturnsTheAuthorizedWorkspaceForMembers(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(
            new Email('reader@example.test'),
            new FirstName('Workspace'),
            new LastName('Reader')
        );
        $workspace->addUser($member);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->willReturn($workspace);

        $control = new WorkspaceAccessControl($dispatcher);

        self::assertSame(
            $workspace,
            $control->getGrantedWorkspace(
                Permission::WORKSPACE_READ,
                $member,
                (string) $workspace->getId()
            )
        );
    }
}
