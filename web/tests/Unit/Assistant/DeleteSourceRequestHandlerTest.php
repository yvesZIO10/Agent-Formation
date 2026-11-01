<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Sources\DeleteSource;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class DeleteSourceRequestHandlerTest extends TestCase
{
    public function testReferencedSourceReturnsConflictWithoutDeleting(): void
    {
        $user = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User')
        );
        $id = new Id();

        $access = $this->createMock(SourceAccessControl::class);
        $access->expects(self::once())->method('denyUnlessGranted');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $sources = $this->createMock(DataUnitRepositoryInterface::class);
        $sources->method('isInUse')->willReturn(true);

        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $id);

        try {
            (new DeleteSource($access, $dispatcher, $sources))->handle($request);
            self::fail('A referenced source must not be deleted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::CONFLICT, $exception->statusCode);
            // The code stays for the logic; the person reads a sentence (r20).
            self::assertSame('source_in_use', $exception->errorCode);
        }
    }
}
