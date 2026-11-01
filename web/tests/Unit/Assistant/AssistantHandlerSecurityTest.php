<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Domain\ValueObjects\Visibility;
use Assistant\Application\Commands\CreateAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\ValueObjects\Url;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\RequestHandlers\Api\Assistants\CreateAssistantRequestHandler;
use Presentation\RequestHandlers\Api\Assistants\UpdateAssistantRequestHandler;
use Presentation\Services\AssistantAvatarService;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AssistantHandlerSecurityTest extends TestCase
{
    public function testNewUserAssistantDefaultsToPrivate(): void
    {
        $user = $this->user();
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('isAssistantCapExceeded')->willReturn(false);
        $workspace->method('getSubscription')->willReturn(null);
        $assistant = new AssistantEntity(new Name('Private assistant'));
        $assistant->setOwner($workspace, $user);
        $captured = null;

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $command) use (&$captured, $assistant): object {
                $captured = $command;
                return $assistant;
            }
        );

        $handler = new CreateAssistantRequestHandler(
            $this->createStub(Validator::class),
            $dispatcher,
            $this->withoutConstructor(AssistantAvatarService::class),
            $this->withoutConstructor(WorkspaceModelAccessService::class),
            true,
            true
        );
        $handler->handle($this->request(
            $user,
            $workspace,
            ['name' => 'Private assistant']
        ));

        self::assertInstanceOf(CreateAssistantCommand::class, $captured);
        self::assertSame(Visibility::PRIVATE, $captured->visibility);
    }

    public function testPublishingAssistantWithSourcesRequiresConfirmation(): void
    {
        $user = $this->user();
        $workspace = $user->getCurrentWorkspace();
        $assistant = new AssistantEntity(new Name('Sourced assistant'));
        $assistant->setOwner($workspace, $user);
        $source = new LinkUnitEntity(new Url('https://example.test/source'));
        $source->setOwner($workspace, $user);
        $assistant->addDataUnit($source);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($assistant);
        $handler = new UpdateAssistantRequestHandler(
            $this->createStub(AssistantAccessControl::class),
            $this->createStub(Validator::class),
            $dispatcher,
            $this->withoutConstructor(AssistantAvatarService::class),
            $this->withoutConstructor(WorkspaceModelAccessService::class)
        );

        $this->expectException(ValidationException::class);
        $handler->handle($this->request(
            $user,
            $workspace,
            ['visibility' => Visibility::PUBLIC->value],
            (string) $assistant->getId()
        ));
    }

    private function request(
        UserEntity $user,
        WorkspaceEntity $workspace,
        array $body,
        ?string $id = null
    ): ServerRequest {
        $request = (new ServerRequest())
            ->withParsedBody($body)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $workspace);

        return $id === null ? $request : $request->withAttribute('id', $id);
    }

    private function user(): UserEntity
    {
        return new UserEntity(
            new Email('assistant-owner@example.test'),
            new FirstName('Assistant'),
            new LastName('Owner')
        );
    }

    /** @template T of object @param class-string<T> $class @return T */
    private function withoutConstructor(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
