<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Assistants\CountAssistantsRequestHandler;
use Presentation\RequestHandlers\Api\Assistants\ListAssistantsRequestHandler;
use Presentation\RequestHandlers\Api\Sources\ListSources;
use Presentation\Services\CountResponseFactory;
use Presentation\Validation\ValidationException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AssistantListValidationTest extends TestCase
{
    public function testAssistantListRejectsInvalidLimitBeforeDispatch(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(ValidationException::class);
        (new ListAssistantsRequestHandler($dispatcher))->handle(
            $this->request(['limit' => '0'])
        );
    }

    public function testGroupedAssistantListRejectsUnknownScope(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(ValidationException::class);
        (new ListAssistantsRequestHandler($dispatcher))->handle(
            $this->request(['group' => '1', 'scope' => 'unknown'])
        );
    }

    public function testAssistantListAndCountRejectUnknownOwner(): void
    {
        $handlers = [
            new ListAssistantsRequestHandler(
                $this->createMock(Dispatcher::class)
            ),
            new CountAssistantsRequestHandler(
                $this->createMock(Dispatcher::class),
                new CountResponseFactory(),
            ),
        ];

        foreach ($handlers as $handler) {
            try {
                $handler->handle($this->request(['owner' => 'foreign']));
                self::fail('Expected invalid owner validation.');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSourceListRejectsInvalidSortBeforeDispatch(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(ValidationException::class);
        (new ListSources($dispatcher))->handle(
            $this->request(['sort' => 'password:desc'])
        );
    }

    private function request(array $query): ServerRequest
    {
        $user = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User')
        );

        return (new ServerRequest())
            ->withQueryParams($query)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(
                WorkspaceEntity::class,
                $user->getCurrentWorkspace()
            );
    }
}
