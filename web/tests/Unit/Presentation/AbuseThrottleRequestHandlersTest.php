<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\Account\ChangePasswordRequestHandler;
use Presentation\RequestHandlers\Api\Account\SendVerificationEmailRequestHandler;
use Presentation\RequestHandlers\Api\Auth\SignupRequestHandler;
use Presentation\RequestHandlers\Mcp\McpOAuthRequestHandler;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Validation\Validator;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\IpService;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Services\AuthenticationRateLimiter;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Application\McpOAuthService;

/** A refused attempt stops before anything is checked, sent or written. */
final class AbuseThrottleRequestHandlersTest extends TestCase
{
    private const IP = '198.51.100.7';

    public function testPasswordChangeIsRefusedPastTheHourlyChecksOfThePerson(): void
    {
        $limits = $this->createMock(AuthenticationRateLimiter::class);
        $limits->method('consumeReauthentication')->willReturn(300);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        try {
            (new ChangePasswordRequestHandler($this->createStub(Validator::class), $dispatcher, $limits))->handle(
                (new ServerRequest(method: 'POST'))
                    ->withAttribute(UserEntity::class, $this->user())
                    ->withParsedBody(['current_password' => 'guess-1', 'password' => 'new-password-1']),
            );
            self::fail('The password check was not limited.');
        } catch (HttpException $e) {
            self::assertSame(StatusCode::TOO_MANY_REQUESTS, $e->statusCode);
        }
    }

    public function testVerificationEmailIsNotSentPastTheHourlyCap(): void
    {
        $limits = $this->createMock(AuthenticationRateLimiter::class);
        $limits->method('consumeVerificationEmail')->willReturn(600);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectExceptionObject(new HttpException('Too many requests. Please try again later.', StatusCode::TOO_MANY_REQUESTS));
        (new SendVerificationEmailRequestHandler($dispatcher, $limits))->handle(
            (new ServerRequest(method: 'POST'))->withAttribute(UserEntity::class, $this->user()),
        );
    }

    public function testSignupIsRefusedPerAddressAndNetworkAddressEvenWithoutCaptcha(): void
    {
        $limits = $this->createMock(AuthenticationRateLimiter::class);
        $limits->expects(self::once())->method('consumeSignup')
            ->with('awa@example.test', self::IP)
            ->willReturn(120);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $response = (new SignupRequestHandler(
            $this->createStub(Validator::class),
            $dispatcher,
            $this->createStub(IpService::class),
            $limits,
            $this->limiterAt(0),
        ))->handle(
            (new ServerRequest(method: 'POST'))
                ->withAttribute(ClientIpMiddleware::class, self::IP)
                ->withParsedBody(['email' => 'awa@example.test', 'first_name' => 'Awa', 'last_name' => 'Kone', 'password' => 'Un-Mot-De-Passe-42']),
        );

        self::assertSame(StatusCode::TOO_MANY_REQUESTS->value, $response->getStatusCode());
        self::assertSame('120', $response->getHeaderLine('Retry-After'));
    }

    public function testMcpClientRegistrationIsCappedPerAddress(): void
    {
        $limiter = $this->limiterAt(McpOAuthRequestHandler::REGISTRATIONS_PER_HOUR_IP + 1);
        // Never reached: the refusal comes first.
        $service = (new ReflectionClass(McpOAuthService::class))->newInstanceWithoutConstructor();

        $urls = new CanonicalPublicUrl('app.example.test', true);
        $response = (new McpOAuthRequestHandler($service, $urls, $limiter))->handle(
            (new ServerRequest(uri: 'https://app.example.test/oauth/mcp/register', method: 'POST'))
                ->withAttribute(ClientIpMiddleware::class, self::IP)
                ->withParsedBody(['client_name' => 'Robot', 'redirect_uris' => ['http://127.0.0.1:41234/cb']]),
        );

        self::assertSame(StatusCode::TOO_MANY_REQUESTS->value, $response->getStatusCode());
        self::assertGreaterThan(0, (int) $response->getHeaderLine('Retry-After'));
    }

    /** The limiter as it stands after this many attempts in the window. */
    private function limiterAt(int $attempts): PersistentRateLimiter
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($attempts);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new PersistentRateLimiter($em, 'test-hmac-key');
    }

    private function user(): UserEntity
    {
        return new UserEntity(
            new Email('throttle@example.test'),
            new FirstName('Awa'),
            new LastName('Kone'),
        );
    }
}
