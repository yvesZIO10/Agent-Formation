<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\{ArtifactFormat, Content, Model, Title};
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\ListArtifactVersionsRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};

final class ListArtifactVersionsAccessTest extends TestCase
{
    public function testOwnerGetsEveryVersion(): void
    {
        $owner = $this->user('versions-owner@example.test');
        $artifact = $this->artifact($owner);

        $response = $this->handler($artifact)->handle($this->request($owner, $artifact));

        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $body['versions']);
    }

    public function testAnotherWorkspaceGetsNotFound(): void
    {
        $artifact = $this->artifact($this->user('versions-owner@example.test'));
        $stranger = $this->user('versions-stranger@example.test');

        try {
            $this->handler($artifact)->handle($this->request($stranger, $artifact));
            self::fail('Another workspace must not read the versions.');
        } catch (NotFoundException $error) {
            self::assertSame('id', $error->param);
        }
    }

    private function handler(ArtifactEntity $artifact): ListArtifactVersionsRequestHandler
    {
        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($artifact);

        return new ListArtifactVersionsRequestHandler(
            new LibraryItemAccessControl(
                $this->createStub(Dispatcher::class),
                new LibraryItemReadPolicy(),
            ),
            $dispatcher,
        );
    }

    private function artifact(UserEntity $owner): ArtifactEntity
    {
        $artifact = new ArtifactEntity(
            $owner->getCurrentWorkspace(),
            $owner,
            new Model('test'),
            'secret',
            new Title('Secret'),
            ArtifactFormat::MARKDOWN,
            new Content('First draft'),
        );
        $artifact->setContent(new Content('Second draft'));

        return $artifact;
    }

    private function request(UserEntity $user, ArtifactEntity $artifact): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute('id', (string) $artifact->getId())
            ->withAttribute(UserEntity::class, $user);
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Versions'),
            new LastName('Tester'),
        );
    }
}
