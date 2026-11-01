<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\Auth\BasicAuthRequestHandler;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Somnambulist\Components\Validation\Factory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use User\Application\CommandHandlers\BasicAuthCommandHandler;
use User\Application\Commands\BasicAuthCommand;
use User\Application\Services\AuthenticationRateLimiter;
use User\Application\Services\PasswordVerificationDecoy;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;

/**
 * US-022: regression tests for the password login endpoint.
 */
final class BasicAuthSecurityTest extends TestCase
{
    private const KNOWN_EMAIL = 'known@example.test';
    private const KNOWN_PASSWORD = 'Genuine-Passphrase-2026!';
    private const DECOY_CACHE_KEY = 'security.password_verification_decoy';

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    /**
     * @dataProvider incompleteCredentials
     */
    public function testMissingCredentialsAreRejectedBeforeAnyLookup(array $body): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $limiter = $this->createMock(AuthenticationRateLimiter::class);
        $limiter->expects(self::never())->method('consumeLogin');

        $this->expectException(ValidationException::class);

        $this->handler($dispatcher, $limiter)->handle($this->request($body));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function incompleteCredentials(): iterable
    {
        yield 'no password' => [['email' => self::KNOWN_EMAIL]];
        yield 'blank password' => [['email' => self::KNOWN_EMAIL, 'password' => ' ']];
        yield 'no email' => [['password' => self::KNOWN_PASSWORD]];
        yield 'malformed email' => [['email' => 'not-an-email', 'password' => self::KNOWN_PASSWORD]];
    }

    /**
     * @dataProvider refusedCredentials
     */
    public function testInvalidCredentialsAreRefusedWithAGenericResponse(
        string $email,
        string $password,
    ): void {
        $response = $this->handler(
            $this->realDispatcher(),
            $this->openLimiter(),
        )->handle($this->request(['email' => $email, 'password' => $password]));

        self::assertSame(StatusCode::UNAUTHORIZED->value, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedCredentials(): iterable
    {
        yield 'unknown account, historical decoy plaintext "password"' => [
            'nobody@example.test', 'password',
        ];
        yield 'known account, historical decoy plaintext "password"' => [
            self::KNOWN_EMAIL, 'password',
        ];
        yield 'known account, wrong password' => [
            self::KNOWN_EMAIL, 'Genuine-Passphrase-2026?',
        ];
        yield 'known account, hardcoded-looking credentials' => [
            self::KNOWN_EMAIL, 'admin',
        ];
        yield 'known account, the decoy cache key as password' => [
            self::KNOWN_EMAIL, self::DECOY_CACHE_KEY,
        ];
    }

    public function testUnknownAccountStillPaysAPasswordComparison(): void
    {
        self::assertFalse($this->cache->hasItem(self::DECOY_CACHE_KEY));

        $this->handler($this->realDispatcher(), $this->openLimiter())->handle(
            $this->request(['email' => 'nobody@example.test', 'password' => 'password']),
        );

        // The decoy hash only exists once a comparison has been performed.
        self::assertTrue($this->cache->hasItem(self::DECOY_CACHE_KEY));
    }

    public function testHandlerNoLongerEmbedsAPasswordHash(): void
    {
        $reflection = new ReflectionClass(BasicAuthRequestHandler::class);

        self::assertFalse($reflection->hasConstant('DUMMY_PASSWORD_HASH'));
        self::assertDoesNotMatchRegularExpression(
            '/\$2[aby]\$\d{2}\$/',
            (string) file_get_contents((string) $reflection->getFileName()),
        );
    }

    private function handler(
        Dispatcher $dispatcher,
        AuthenticationRateLimiter $limiter,
    ): BasicAuthRequestHandler {
        return new BasicAuthRequestHandler(
            new Validator(new Factory()),
            $dispatcher,
            $limiter,
            new PasswordVerificationDecoy($this->cache),
        );
    }

    /**
     * A dispatcher backed by the real authentication command handler and a
     * repository holding exactly one account.
     */
    private function realDispatcher(): Dispatcher
    {
        $known = new UserEntity(
            new Email(self::KNOWN_EMAIL),
            new FirstName('Known'),
            new LastName('Account'),
        );
        $known->setPassword(new Password(self::KNOWN_PASSWORD));

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willReturnCallback(
            static function (Email $email) use ($known): UserEntity {
                if ($email->value === self::KNOWN_EMAIL) {
                    return $known;
                }

                throw new UserNotFoundException($email);
            },
        );
        $commandHandler = new BasicAuthCommandHandler($users, new PasswordVerificationDecoy($this->cache));

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static fn (BasicAuthCommand $cmd): UserEntity => $commandHandler->handle($cmd),
        );

        return $dispatcher;
    }

    private function openLimiter(): AuthenticationRateLimiter
    {
        $limiter = $this->createMock(AuthenticationRateLimiter::class);
        $limiter->method('consumeLogin')->willReturn(0);

        return $limiter;
    }

    /**
     * @param array<string, string> $body
     */
    private function request(array $body): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(ClientIpMiddleware::class, '203.0.113.9')
            ->withParsedBody($body);
    }
}
