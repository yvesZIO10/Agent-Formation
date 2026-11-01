<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\UnauthorizedException;
use Presentation\Middlewares\AuthorizationMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/** 24/09 : un membre qui ouvrait une page d'admin était déconnecté (cookie effacé par le 401). */
final class AuthorizationMiddlewareTest extends TestCase
{
    public function testAMemberOpeningAnAdminPageGoesBackToTheAppAndStaysSignedIn(): void
    {
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Bea'), new LastName('Member'));

        $response = (new AuthorizationMiddleware())->process($this->request('/admin/agents', $member), $this->handler());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/app', $response->getHeaderLine('Location'));
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));

        $this->expectException(UnauthorizedException::class);
        (new AuthorizationMiddleware())->process($this->request('/admin/api/agents', $member), $this->handler());
    }

    public function testAnAdminStillReachesTheAdmin(): void
    {
        $admin = new UserEntity(new Email('admin@example.test'), new FirstName('Alice'), new LastName('Admin'));
        $admin->setRole(Role::ADMIN);

        self::assertSame(204, (new AuthorizationMiddleware())->process($this->request('/admin/agents', $admin), $this->handler())->getStatusCode());
    }

    /** Audit Infosoluces C2-35 : « /auth/ » ou « /admin » cherchés n'importe où dans le chemin. */
    public function testOnlyTheAuthenticationApiIsOpenToAnonymousVisitors(): void
    {
        self::assertSame(204, (new AuthorizationMiddleware())->process($this->request('/api/auth/basic'), $this->handler())->getStatusCode());

        $this->expectException(UnauthorizedException::class);
        (new AuthorizationMiddleware())->process($this->request('/api/library/auth/items'), $this->handler());
    }

    public function testAPathThatMerelyContainsAdminIsNotTheAdmin(): void
    {
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Bea'), new LastName('Member'));

        self::assertSame(204, (new AuthorizationMiddleware())->process($this->request('/app/administration', $member), $this->handler())->getStatusCode());
    }

    private function request(string $path, ?UserEntity $user = null): ServerRequestInterface
    {
        return (new ServerRequest([], [], $path, 'GET'))->withAttribute(UserEntity::class, $user);
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface { return new EmptyResponse(); }
        };
    }
}
