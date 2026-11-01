<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Affiliate\Domain\Repositories\AffiliateRepositoryInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\CaptchaMiddleware;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\Account\ChangePasswordRequestHandler;
use Presentation\RequestHandlers\Api\Auth\SignupRequestHandler;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\IpService;
use Somnambulist\Components\Validation\Factory;
use Tests\Support\Fixtures;
use User\Application\CommandHandlers\CreateUserCommandHandler;
use User\Application\CommandHandlers\UpdatePasswordCommandHandler;
use User\Application\Commands\CreateUserCommand;
use User\Application\Commands\UpdatePasswordCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Events\UserPasswordUpdatedEvent;
use User\Domain\Exceptions\EmailTakenException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\Password;
use User\Infrastructure\Services\EmailChecker;

/**
 * C2-25: the sign-up and the password change, which had no coverage, run
 * through their real validation and command handlers. Providers and the
 * database are simulated.
 */
final class SignupAndPasswordChangeTest extends TestCase
{
    private ?string $previousKey = null;

    protected function setUp(): void
    {
        // The answers carry a session token signed with the application key.
        $this->previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('signup-test-key-', 4);
    }

    protected function tearDown(): void
    {
        if ($this->previousKey === null) {
            unset($_ENV['JWT_TOKEN']);
        } else {
            $_ENV['JWT_TOKEN'] = $this->previousKey;
        }
    }

    public function testASignupCreatesAnActiveAccountWithItsPassword(): void
    {
        $added = null;
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('add')->willReturnCallback(static function (UserEntity $user) use (&$added, $users) {
            $added = $user;

            return $users;
        });

        $response = $this->signup($users)->handle($this->signupRequest([
            'first_name' => 'Léa',
            'last_name' => 'Martin',
            'email' => 'lea@example.test',
            'password' => 'Correct-Horse-Battery-42',
        ]));

        self::assertSame(StatusCode::OK->value, $response->getStatusCode());
        self::assertInstanceOf(UserEntity::class, $added);
        self::assertSame('lea@example.test', $added->getEmail()->value);
        self::assertTrue($added->hasPassword());
        self::assertTrue($added->verifyPassword(new Password('Correct-Horse-Battery-42')));
        self::assertSame('203.0.113.9', $added->getIp()->value);
    }

    /** @dataProvider invalidSignups */
    public function testAnInvalidSignupIsRefusedBeforeAnythingIsCreated(array $payload, string $field): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->expects(self::never())->method('add');

        try {
            $this->signup($users)->handle($this->signupRequest($payload));
            self::fail('The sign-up was accepted.');
        } catch (ValidationException $exception) {
            self::assertSame($field, $exception->getParam());
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalidSignups(): iterable
    {
        $valid = [
            'first_name' => 'Léa',
            'last_name' => 'Martin',
            'email' => 'lea@example.test',
            'password' => 'Correct-Horse-Battery-42',
        ];

        yield 'no email' => [['email' => ''] + $valid, 'email'];
        yield 'malformed email' => [['email' => 'not-an-email'] + $valid, 'email'];
        yield 'no first name' => [['first_name' => ''] + $valid, 'first_name'];
        yield 'short password' => [['password' => 'Ab1!'] + $valid, 'password'];
        yield 'common password' => [['password' => 'password1234'] + $valid, 'password'];
        yield 'password equal to the email' => [['password' => 'lea@example.test'] + $valid, 'password'];
    }

    public function testADuplicateEmailAnswersAConflictWithoutDetail(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('add')->willThrowException(new EmailTakenException(new Email('lea@example.test')));

        try {
            $this->signup($users)->handle($this->signupRequest([
                'first_name' => 'Léa',
                'last_name' => 'Martin',
                'email' => 'lea@example.test',
                'password' => 'Correct-Horse-Battery-42',
            ]));
            self::fail('A duplicate e-mail was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::CONFLICT, $exception->statusCode);
        }
    }

    public function testTheSignupIsClosedWhenTheSiteDisablesIt(): void
    {
        $this->expectException(NotFoundException::class);

        $this->signup($this->createMock(UserRepositoryInterface::class), signupEnabled: false)
            ->handle($this->signupRequest(['email' => 'lea@example.test']));
    }

    public function testTheSignupRunsBehindTheCaptchaAndTheClientAddress(): void
    {
        $middlewares = [];
        foreach ((new ReflectionClass(SignupRequestHandler::class))->getAttributes() as $attribute) {
            $middlewares = [...$middlewares, ...array_values($attribute->getArguments())];
        }

        self::assertContains(CaptchaMiddleware::class, $middlewares);
        self::assertContains(ClientIpMiddleware::class, $middlewares);
    }

    public function testThePasswordChangeNeedsTheCurrentPasswordAndRevokesTheOtherSessions(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $user->setPassword(new Password('Old-Password-Of-Mine-1'));
        $sessionVersion = $user->getSessionVersion();
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())->method('dispatch')->with(self::isInstanceOf(UserPasswordUpdatedEvent::class));

        $response = $this->changePassword($events)->handle($this->changeRequest($user, [
            'current_password' => 'Old-Password-Of-Mine-1',
            'password' => 'New-Password-Of-Mine-2',
        ]));

        self::assertSame(StatusCode::OK->value, $response->getStatusCode());
        self::assertTrue($user->verifyPassword(new Password('New-Password-Of-Mine-2')));
        self::assertSame($sessionVersion + 1, $user->getSessionVersion(), 'every other session is revoked');
    }

    /** @dataProvider refusedPasswordChanges */
    public function testAPasswordChangeIsRefusedWhenTheCurrentPasswordIsWrongOrTheNewOneUnfit(
        string $current,
        string $new,
        string $exception,
    ): void {
        [$user] = Fixtures::userAndWorkspace();
        $user->setPassword(new Password('Old-Password-Of-Mine-1'));
        $sessionVersion = $user->getSessionVersion();
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('dispatch');

        try {
            $this->changePassword($events)->handle($this->changeRequest($user, [
                'current_password' => $current,
                'password' => $new,
            ]));
            self::fail('The password change was accepted.');
        } catch (HttpException | ValidationException $caught) {
            self::assertInstanceOf($exception, $caught);
        }

        self::assertTrue($user->verifyPassword(new Password('Old-Password-Of-Mine-1')), 'the password did not change');
        self::assertSame($sessionVersion, $user->getSessionVersion(), 'no session was revoked');
    }

    /** @return iterable<string, array{string, string, class-string}> */
    public static function refusedPasswordChanges(): iterable
    {
        yield 'wrong current password' => ['Not-The-Current-One-9', 'New-Password-Of-Mine-2', HttpException::class];
        yield 'same as the old one' => ['Old-Password-Of-Mine-1', 'Old-Password-Of-Mine-1', HttpException::class];
        yield 'common new password' => ['Old-Password-Of-Mine-1', 'password1234', ValidationException::class];
        yield 'too short new password' => ['Old-Password-Of-Mine-1', 'Ab1!', ValidationException::class];
    }

    private function signup(UserRepositoryInterface $users, bool $signupEnabled = true): SignupRequestHandler
    {
        $checker = $this->createMock(EmailChecker::class);
        $checker->method('isValid')->willReturn(true);
        $handler = new CreateUserCommandHandler(
            $users,
            $this->createStub(AffiliateRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            $checker,
        );
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $command) use ($handler): mixed {
            self::assertInstanceOf(CreateUserCommand::class, $command);

            return $handler->handle($command);
        });
        $ips = $this->createMock(IpService::class);
        $ips->method('getIpInfo')->willReturn(null);

        return new SignupRequestHandler(new Validator(new Factory()), $dispatcher, $ips, true, $signupEnabled);
    }

    private function changePassword(EventDispatcherInterface $events): ChangePasswordRequestHandler
    {
        $handler = new UpdatePasswordCommandHandler($this->createStub(UserRepositoryInterface::class), $events);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $command) use ($handler): mixed {
            self::assertInstanceOf(UpdatePasswordCommand::class, $command);

            return $handler->handle($command);
        });

        return new ChangePasswordRequestHandler(new Validator(new Factory()), $dispatcher);
    }

    /** @param array<string, string> $payload */
    private function signupRequest(array $payload): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(ClientIpMiddleware::class, '203.0.113.9')
            ->withParsedBody($payload);
    }

    /** @param array<string, string> $payload */
    private function changeRequest(UserEntity $user, array $payload): ServerRequest
    {
        return (new ServerRequest())->withAttribute(UserEntity::class, $user)->withParsedBody($payload);
    }
}
