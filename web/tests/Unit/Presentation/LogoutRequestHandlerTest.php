<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use Presentation\RequestHandlers\LogoutRequestHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;

final class LogoutRequestHandlerTest extends TestCase
{
    public function testItAllowsAnApplicationRelativeRedirect(): void
    {
        $request = (new ServerRequest())->withQueryParams([
            'redirect' => '/app/workspaces?tab=recent',
        ]);

        $response = $this->handler()->handle($request);

        self::assertSame(
            '/app/workspaces?tab=recent',
            $response->getHeaderLine('Location')
        );
    }

    /** @dataProvider unsafeRedirectProvider */
    public function testItRejectsExternalAndAmbiguousRedirects(mixed $redirect): void
    {
        $request = (new ServerRequest())->withQueryParams([
            'redirect' => $redirect,
        ]);

        $response = $this->handler()->handle($request);

        self::assertSame('/', $response->getHeaderLine('Location'));
    }

    public static function unsafeRedirectProvider(): array
    {
        return [
            'absolute URL' => ['https://evil.example/'],
            'scheme relative URL' => ['//evil.example/'],
            'encoded scheme relative URL' => ['/%2f%2fevil.example/'],
            'double encoded scheme relative URL' => ['/%252f%252fevil.example/'],
            'backslash authority' => ['/\\evil.example/'],
            'encoded backslash authority' => ['/%5cevil.example/'],
            'header injection' => ["/app\r\nX-Evil: yes"],
            'non-string' => [['/app']],
        ];
    }

    public function testLogoutRevokesSessionsAndClearsBothCookies(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $version = $user->getSessionVersion();
        $repo = $this->createMock(UserRepositoryInterface::class);
        $repo->expects(self::once())->method('flush');

        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withCookieParams(['user' => 'jwt', 'csrf' => 'csrf-token']);
        $response = (new LogoutRequestHandler($repo))->handle($request);

        self::assertSame($version + 1, $user->getSessionVersion());
        $headers = $response->getHeader('Set-Cookie');
        self::assertCount(2, $headers);
        self::assertStringContainsString('Max-Age=0', $headers[0]);
        self::assertStringContainsString('Max-Age=0', $headers[1]);
    }

    private function handler(): LogoutRequestHandler
    {
        return new LogoutRequestHandler(
            $this->createStub(UserRepositoryInterface::class)
        );
    }
}
