<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\RequestBodyParserMiddleware;
use Presentation\Middlewares\UserMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** What a request must be to reach sign-in, and what an API key opens. */
final class AuthenticationBoundaryTest extends TestCase
{
    /** @var list<ServerRequestInterface> */
    private array $handled = [];

    /** @return iterable<string,array{string}> */
    public static function bodiesAnotherSiteCanSend(): iterable
    {
        yield 'HTML form' => ['application/x-www-form-urlencoded'];
        yield 'multipart form' => ['multipart/form-data; boundary=x'];
        yield 'no-cors fetch dressed as JSON' => ['text/plain; application/json'];
        yield 'no type' => [''];
    }

    /** @dataProvider bodiesAnotherSiteCanSend */
    public function testSignInTakesOnlyJson(string $type): void
    {
        $request = new ServerRequest(uri: 'https://app.example.test/API/auth/basic/', method: 'POST');
        if ($type !== '') {
            $request = $request->withHeader('Content-Type', $type);
        }

        $response = (new RequestBodyParserMiddleware())->process($request, $this->handler());

        self::assertSame(415, $response->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testJsonSignInAndOtherFormsStillPass(): void
    {
        $parser = new RequestBodyParserMiddleware();

        $parser->process(
            (new ServerRequest(uri: '/api/auth/basic', method: 'POST'))
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withBody((new StreamFactory())->createStream('{"email":"awa@example.test"}')),
            $this->handler(),
        );
        $parser->process(
            (new ServerRequest(uri: '/api/account/avatar', method: 'POST'))
                ->withHeader('Content-Type', 'multipart/form-data; boundary=x'),
            $this->handler(),
        );

        self::assertCount(2, $this->handled);
        self::assertSame('awa@example.test', $this->handled[0]->getParsedBody()->email);
    }

    public function testAnApiKeyNeverOpensTheAdministration(): void
    {
        $user = new UserEntity(new Email('key@example.test'), new FirstName('Awa'), new LastName('Kone'));
        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($user);
        $middleware = new UserMiddleware(
            $dispatcher,
            $this->createStub(WorkspaceMembershipRepositoryInterface::class),
            $this->createStub(WorkspaceScope::class),
            true,
        );

        $middleware->process((new ServerRequest(uri: '/admin/api/users'))->withHeader('X-Api-Key', 'a-key'), $this->handler());
        $middleware->process((new ServerRequest(uri: '/api/library'))->withHeader('X-Api-Key', 'a-key'), $this->handler());

        self::assertNull($this->handled[0]->getAttribute(UserEntity::class));
        self::assertSame($user, $this->handled[1]->getAttribute(UserEntity::class));
    }

    private function handler(): RequestHandlerInterface
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(function (ServerRequestInterface $request): Response {
            $this->handled[] = $request;

            return new Response();
        });

        return $handler;
    }
}
